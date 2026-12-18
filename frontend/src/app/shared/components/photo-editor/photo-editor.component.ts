import {
  AfterViewInit,
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  EventEmitter,
  HostListener,
  Input,
  OnDestroy,
  Output,
  ViewChild,
  ViewEncapsulation,
  inject,
  signal,
} from '@angular/core';
import type Cropper from 'cropperjs';

/** Lado mayor maximo de la foto que se sube (px). */
const LADO_MAX = 2000;
/** Resolucion de trabajo: mayor que LADO_MAX para que un recorte chico no pierda detalle
 *  (y bajo el limite de canvas de iOS, ~16 MP). */
const LADO_TRABAJO = 3000;
/** Limite del backend: 10 MB. Dejamos margen. */
const PESO_MAX = 9.5 * 1024 * 1024;

interface Proporcion {
  etiqueta: string;
  valor: number; // NaN = libre
}

/**
 * Editor de fotos para el admin: recortar (libre / 1:1 / 3:4 / 4:5),
 * rotar 90°, voltear. Corrige la orientacion EXIF y reduce a ~2000 px.
 * Emite un File JPEG listo para subir.
 */
@Component({
  selector: 'app-photo-editor',
  standalone: true,
  changeDetection: ChangeDetectionStrategy.OnPush,
  encapsulation: ViewEncapsulation.None,
  template: `
    <div class="pe-backdrop" role="dialog" aria-modal="true" aria-label="Editar foto">
      <div class="pe-panel">
        <header class="pe-head">
          <h2>{{ titulo }}</h2>
          <button type="button" class="pe-close" (click)="cancelar.emit()" aria-label="Cancelar">✕</button>
        </header>

        <div class="pe-stage" #stage>
          <img #img alt="Foto a editar" class="pe-img">
          @if (cargando()) {
            <div class="pe-loading"><span class="spinner"></span> Preparando foto...</div>
          }
        </div>

        @if (error()) {
          <p class="pe-error">{{ error() }}</p>
        }

        <div class="pe-tools">
          <div class="pe-group" role="group" aria-label="Proporcion del recorte">
            @for (p of proporciones; track p.etiqueta) {
              <button
                type="button"
                class="pe-chip"
                [class.sel]="p.etiqueta === proporcion()"
                [disabled]="!listo()"
                (click)="elegirProporcion(p)"
              >{{ p.etiqueta }}</button>
            }
          </div>
          <div class="pe-group" role="group" aria-label="Girar y voltear">
            <button type="button" class="pe-tool" [disabled]="!listo()" (click)="rotar(-90)" title="Girar a la izquierda">
              <span aria-hidden="true">↺</span><small>Girar izq.</small>
            </button>
            <button type="button" class="pe-tool" [disabled]="!listo()" (click)="rotar(90)" title="Girar a la derecha">
              <span aria-hidden="true">↻</span><small>Girar der.</small>
            </button>
            <button type="button" class="pe-tool" [disabled]="!listo()" (click)="voltear()" title="Voltear horizontal">
              <span aria-hidden="true">⇋</span><small>Voltear</small>
            </button>
            <button type="button" class="pe-tool" [disabled]="!listo()" (click)="restablecer()" title="Deshacer recorte">
              <span aria-hidden="true">⟲</span><small>Reiniciar</small>
            </button>
          </div>
        </div>

        <p class="pe-hint">Arrastra las esquinas para recortar. Mueve la foto con el dedo o pellizca para acercar.</p>

        <footer class="pe-actions">
          <button type="button" class="pe-btn pe-btn-outline" [disabled]="procesando() || cargando()" (click)="usarSinEditar()">
            Usar foto sin editar
          </button>
          <button type="button" class="pe-btn pe-btn-primary" [disabled]="!listo() || procesando()" (click)="confirmar()">
            @if (procesando()) {
              <span class="spinner"></span> Guardando...
            } @else {
              ✓ Usar foto recortada
            }
          </button>
        </footer>
      </div>
    </div>
  `,
  styleUrls: ['./photo-editor.component.scss'],
})
export class PhotoEditorComponent implements AfterViewInit, OnDestroy {
  @Input({ required: true }) file!: File;
  @Input() titulo = 'Editar foto';
  @Output() listoArchivo = new EventEmitter<File>();
  @Output() cancelar = new EventEmitter<void>();

  @ViewChild('img', { static: true }) imgRef!: ElementRef<HTMLImageElement>;
  @ViewChild('stage', { static: true }) stageRef!: ElementRef<HTMLElement>;

  readonly proporciones: Proporcion[] = [
    { etiqueta: 'Libre', valor: NaN },
    { etiqueta: '1:1', valor: 1 },
    { etiqueta: '3:4', valor: 3 / 4 },
    { etiqueta: '4:5', valor: 4 / 5 },
  ];

  cargando = signal(true);
  procesando = signal(false);
  listo = signal(false);
  error = signal('');
  proporcion = signal('Libre');

  private cropper: Cropper | null = null;
  /** Foto actual (orientacion corregida, rotada/volteada, <= LADO_TRABAJO). */
  private lienzo: HTMLCanvasElement | null = null;
  private urlActual = '';
  private urlsViejas: string[] = [];
  private overflowPrevio = '';
  private destruido = false;
  private observador: ResizeObserver | null = null;
  private host = inject<ElementRef<HTMLElement>>(ElementRef);

  async ngAfterViewInit(): Promise<void> {
    // Se monta en <body>: si el padre es un modal con transform/overflow,
    // position:fixed dejaria de cubrir la pantalla.
    document.body.appendChild(this.host.nativeElement);
    // En el celular el alto util cambia (barra del navegador, giro de pantalla):
    // reacomodamos el recorte cuando cambia el tamano del area de la foto.
    if (typeof ResizeObserver !== 'undefined') {
      this.observador = new ResizeObserver(() => this.ajustar());
      this.observador.observe(this.stageRef.nativeElement);
    }
    this.overflowPrevio = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    try {
      this.lienzo = await this.normalizar(this.file);
      if (this.destruido) return;
      await this.mostrar(this.lienzo);
    } catch {
      this.error.set('No se pudo abrir esta foto para editarla. Puedes usarla tal cual.');
      this.cargando.set(false);
    }
  }

  ngOnDestroy(): void {
    this.destruido = true;
    this.observador?.disconnect();
    document.body.style.overflow = this.overflowPrevio;
    this.cropper?.destroy();
    this.host.nativeElement.remove();
    [this.urlActual, ...this.urlsViejas].filter(Boolean).forEach((u) => URL.revokeObjectURL(u));
  }

  @HostListener('document:keydown.escape')
  onEscape(): void {
    if (!this.procesando()) this.cancelar.emit();
  }

  elegirProporcion(p: Proporcion): void {
    this.proporcion.set(p.etiqueta);
    this.cropper?.setAspectRatio(p.valor);
  }

  async rotar(grados: 90 | -90): Promise<void> {
    if (!this.lienzo) return;
    const src = this.lienzo;
    const c = document.createElement('canvas');
    c.width = src.height;
    c.height = src.width;
    const ctx = c.getContext('2d')!;
    ctx.translate(c.width / 2, c.height / 2);
    ctx.rotate((grados * Math.PI) / 180);
    ctx.drawImage(src, -src.width / 2, -src.height / 2);
    this.lienzo = c;
    await this.mostrar(c);
  }

  async voltear(): Promise<void> {
    if (!this.lienzo) return;
    const src = this.lienzo;
    const c = document.createElement('canvas');
    c.width = src.width;
    c.height = src.height;
    const ctx = c.getContext('2d')!;
    ctx.translate(c.width, 0);
    ctx.scale(-1, 1);
    ctx.drawImage(src, 0, 0);
    this.lienzo = c;
    await this.mostrar(c);
  }

  restablecer(): void {
    this.cropper?.reset();
  }

  async confirmar(): Promise<void> {
    if (!this.cropper) return;
    this.procesando.set(true);
    try {
      const canvas = this.cropper.getCroppedCanvas({
        maxWidth: LADO_MAX,
        maxHeight: LADO_MAX,
        fillColor: '#ffffff',
        imageSmoothingEnabled: true,
        imageSmoothingQuality: 'high',
      });
      this.listoArchivo.emit(await this.aArchivo(canvas));
    } catch {
      this.error.set('No se pudo guardar el recorte. Intenta otra vez.');
    } finally {
      this.procesando.set(false);
    }
  }

  async usarSinEditar(): Promise<void> {
    this.procesando.set(true);
    try {
      // Aun "sin editar" corregimos orientacion y tamano para no pasar los 10 MB.
      // (Si ya giro/volteo, se respeta: solo se omite el recorte.)
      const canvas = this.lienzo ?? (await this.normalizar(this.file));
      this.listoArchivo.emit(await this.aArchivo(canvas));
    } catch {
      // Si el navegador no puede leerla (p. ej. HEIC en escritorio), va tal cual.
      this.listoArchivo.emit(this.file);
    } finally {
      this.procesando.set(false);
    }
  }

  /** Dibuja la foto en un canvas: el navegador aplica la orientacion EXIF y reducimos a LADO_TRABAJO. */
  private async normalizar(file: File): Promise<HTMLCanvasElement> {
    const url = URL.createObjectURL(file);
    try {
      const img = new Image();
      img.decoding = 'async';
      img.src = url;
      await img.decode();
      const w = img.naturalWidth;
      const h = img.naturalHeight;
      const escala = Math.min(1, LADO_TRABAJO / Math.max(w, h));
      const c = document.createElement('canvas');
      c.width = Math.round(w * escala);
      c.height = Math.round(h * escala);
      const ctx = c.getContext('2d')!;
      ctx.fillStyle = '#ffffff';
      ctx.fillRect(0, 0, c.width, c.height);
      ctx.imageSmoothingQuality = 'high';
      ctx.drawImage(img, 0, 0, c.width, c.height);
      return c;
    } finally {
      URL.revokeObjectURL(url);
    }
  }

  private async mostrar(canvas: HTMLCanvasElement): Promise<void> {
    this.listo.set(false);
    this.cargando.set(true);
    const blob = await this.aBlob(canvas, 'image/jpeg', 0.92);
    if (this.destruido) return;
    const url = URL.createObjectURL(blob);
    if (this.urlActual) this.urlsViejas.push(this.urlActual);
    this.urlActual = url;

    if (this.cropper) {
      this.cropper.replace(url);
    } else {
      const { default: CropperCtor } = await import('cropperjs');
      if (this.destruido) return;
      const img = this.imgRef.nativeElement;
      img.src = url;
      this.cropper = new CropperCtor(img, {
        viewMode: 1,
        dragMode: 'move',
        aspectRatio: this.aspectoActual(),
        autoCropArea: 0.92,
        checkOrientation: false, // ya corregida al dibujar en canvas
        background: false,
        responsive: true,
        restore: false,
        guides: true,
        center: true,
        toggleDragModeOnDblclick: false,
        ready: () => {
          this.cargando.set(false);
          this.listo.set(true);
          requestAnimationFrame(() => this.ajustar());
          // Recien ahora la foto anterior ya no se usa (en un celular lento puede tardar).
          this.urlsViejas.splice(0).forEach((u) => URL.revokeObjectURL(u));
        },
      });
    }
  }

  /** Cropper v1 solo se reacomoda con el evento resize de la ventana; esto lo fuerza
   *  si el contenedor se midio con un tamano distinto al del area visible. */
  private ajustar(): void {
    if (!this.listo()) return; // antes de 'ready' Cropper aun no tiene contenedor
    const cropper = this.cropper as unknown as { resize?: () => void } | null;
    cropper?.resize?.();
  }

  private aspectoActual(): number {
    return this.proporciones.find((p) => p.etiqueta === this.proporcion())?.valor ?? NaN;
  }

  private async aArchivo(origen: HTMLCanvasElement): Promise<File> {
    const canvas = this.reducir(origen, LADO_MAX);
    let calidad = 0.9;
    let blob = await this.aBlob(canvas, 'image/jpeg', calidad);
    while (blob.size > PESO_MAX && calidad > 0.5) {
      calidad -= 0.1;
      blob = await this.aBlob(canvas, 'image/jpeg', calidad);
    }
    const base = (this.file.name || 'foto').replace(/\.[^.]+$/, '') || 'foto';
    return new File([blob], `${base}.jpg`, { type: 'image/jpeg', lastModified: Date.now() });
  }

  private reducir(src: HTMLCanvasElement, max: number): HTMLCanvasElement {
    const escala = max / Math.max(src.width, src.height);
    if (escala >= 1) return src;
    const c = document.createElement('canvas');
    c.width = Math.round(src.width * escala);
    c.height = Math.round(src.height * escala);
    const ctx = c.getContext('2d')!;
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(src, 0, 0, c.width, c.height);
    return c;
  }

  private aBlob(canvas: HTMLCanvasElement, tipo: string, calidad: number): Promise<Blob> {
    return new Promise((resolve, reject) =>
      canvas.toBlob((b) => (b ? resolve(b) : reject(new Error('toBlob'))), tipo, calidad),
    );
  }
}
