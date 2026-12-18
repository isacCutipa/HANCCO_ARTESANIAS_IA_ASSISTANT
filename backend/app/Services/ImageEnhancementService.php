<?php

namespace App\Services;

use App\Models\Imagen;
use App\Models\Maniqui;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class ImageEnhancementService
{
    /** Lado mayor (px) con el que se envian las fotos a Gemini. */
    protected const LADO_MAXIMO_IA = 1600;

    public function __construct(
        protected CloudflareR2Service $r2,
        protected GeminiService $gemini,
    ) {}

    public function mejorarImagen(Imagen $imagen, int $maniquiId): Imagen
    {
        $maniqui = Maniqui::where('activo', true)->findOrFail($maniquiId);

        if (empty($maniqui->url_referencia)) {
            throw new RuntimeException(
                'El maniqui "'.$maniqui->nombre.'" no tiene imagen cargada. Editalo en Maniquies y sube una foto.'
            );
        }

        $producto = $imagen->producto()->firstOrFail();

        $prendaBytes = $this->descargar($imagen->url_cloudflare_s3);
        $maniquiBytes = $this->descargar($maniqui->url_referencia);

        $prenda = $this->prepararParaIa($prendaBytes);
        $base = $this->prepararParaIa($maniquiBytes);

        $resultado = $this->gemini->generarImagenManiqui(
            base64_encode($prenda['bytes']),
            $prenda['mime'],
            base64_encode($base['bytes']),
            $base['mime'],
            [
                'producto' => $producto->nombre,
                'categoria' => $producto->categoria?->nombre,
                'material' => $producto->material,
                'color' => $producto->color,
                'maniqui' => $maniqui->nombre,
                'maniqui_descripcion' => $maniqui->descripcion,
            ],
        );

        $this->reemplazarIaAnterior($producto->id, $imagen->id, $maniqui->id);

        $subida = $this->r2->subirDesdeBase64(
            $resultado['data'],
            $this->extensionDeMime($resultado['mime']),
            $producto->slug,
            CloudflareR2Service::TIPO_IMAGEN_IA,
        );

        $nueva = $producto->imagenes()->create([
            'url_cloudflare_s3' => $subida['url'],
            'generada_ia' => true,
            'es_principal' => false,
            'orden' => $producto->imagenes()->count() + 1,
            'metadata_ia' => [
                'maniqui_id' => $maniqui->id,
                'maniqui_slug' => $maniqui->slug,
                'origen_imagen_id' => $imagen->id,
                'modelo' => config('services.gemini.model_image'),
                'fecha_generacion' => now()->toIso8601String(),
            ],
        ]);

        Log::info('Imagen IA generada', [
            'imagen_id' => $nueva->id,
            'producto_id' => $producto->id,
            'maniqui_id' => $maniqui->id,
        ]);

        return $nueva;
    }

    protected function reemplazarIaAnterior(int $productoId, int $origenImagenId, int $maniquiId): void
    {
        $previas = Imagen::where('producto_id', $productoId)
            ->where('generada_ia', true)
            ->where('metadata_ia->origen_imagen_id', $origenImagenId)
            ->where('metadata_ia->maniqui_id', $maniquiId)
            ->get();

        foreach ($previas as $previa) {
            if (! empty($previa->url_cloudflare_s3)) {
                $this->r2->eliminar($previa->url_cloudflare_s3);
            }
            $previa->delete();
        }
    }

    protected function descargar(string $url): string
    {
        $bytes = $this->r2->obtenerBytes($url);

        if ($bytes === null) {
            $bytes = @file_get_contents($url) ?: null;
        }

        if ($bytes === null || $bytes === '') {
            throw new RuntimeException('No se pudo descargar la imagen: '.$url);
        }

        return $bytes;
    }

    /**
     * Detecta el tipo real por los bytes (no por la extension del archivo) y
     * reduce las fotos grandes del celular: Gemini responde mas rapido y falla
     * menos con imagenes de ~1600 px que con fotos de 4000 px y varios MB.
     *
     * @return array{bytes: string, mime: string}
     */
    protected function prepararParaIa(string $bytes): array
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'image/jpeg';

        if (! function_exists('imagecreatefromstring')) {
            return ['bytes' => $bytes, 'mime' => $mime];
        }

        $info = @getimagesizefromstring($bytes);
        $orientacion = $this->orientacionExif($bytes, $mime);
        if ($info === false || (max($info[0], $info[1]) <= self::LADO_MAXIMO_IA
            && strlen($bytes) <= 4 * 1024 * 1024 && $orientacion === 0)) {
            return ['bytes' => $bytes, 'mime' => $mime];
        }

        $origen = @imagecreatefromstring($bytes);
        if ($origen === false) {
            return ['bytes' => $bytes, 'mime' => $mime];
        }

        // Las fotos del celular suelen venir "acostadas" con una etiqueta EXIF de
        // rotacion que GD ignora; se aplica aqui antes de mandarla a Gemini.
        if ($orientacion !== 0) {
            $rotada = imagerotate($origen, $orientacion, 0);
            if ($rotada !== false) {
                imagedestroy($origen);
                $origen = $rotada;
            }
        }

        $ancho = imagesx($origen);
        $alto = imagesy($origen);
        $escala = min(1, self::LADO_MAXIMO_IA / max($ancho, $alto));
        $nuevoAncho = max(1, (int) round($ancho * $escala));
        $nuevoAlto = max(1, (int) round($alto * $escala));

        // JPEG con fondo blanco: las fotos de prendas no necesitan transparencia.
        $lienzo = imagecreatetruecolor($nuevoAncho, $nuevoAlto);
        imagefill($lienzo, 0, 0, imagecolorallocate($lienzo, 255, 255, 255));
        imagecopyresampled($lienzo, $origen, 0, 0, 0, 0, $nuevoAncho, $nuevoAlto, $ancho, $alto);
        imagedestroy($origen);

        ob_start();
        imagejpeg($lienzo, null, 90);
        $salida = (string) ob_get_clean();
        imagedestroy($lienzo);

        return $salida !== ''
            ? ['bytes' => $salida, 'mime' => 'image/jpeg']
            : ['bytes' => $bytes, 'mime' => $mime];
    }

    /** Angulo (grados, sentido antihorario para imagerotate) segun la etiqueta EXIF. */
    protected function orientacionExif(string $bytes, string $mime): int
    {
        if ($mime !== 'image/jpeg' || ! function_exists('exif_read_data')) {
            return 0;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));

        return match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
    }

    protected function extensionDeMime(string $mime): string
    {
        return match ($mime) {
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => 'png',
        };
    }
}
