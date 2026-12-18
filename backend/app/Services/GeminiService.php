<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class GeminiService
{
    public function __construct(
        protected ?string $apiKey = null,
        protected ?string $model = null,
    ) {
        $this->apiKey = $apiKey ?? config('services.gemini.api_key');
        $this->model = $model ?? config('services.gemini.model', 'gemini-flash-latest');
    }

    public function generarDescripcion(string $nombreProducto, array $atributos = []): string
    {
        $this->asegurarApiKey();

        return $this->stub('descripcion', compact('nombreProducto', 'atributos'));
    }

    public function mejorarDescripcion(string $texto): string
    {
        $this->asegurarApiKey();

        return $this->stub('mejorar_descripcion', ['texto' => $texto]);
    }

    public function generarDescripcionDesdeImagen(
        string $imagenBase64,
        string $mime,
        string $nombreProducto,
        ?string $material = null,
        ?string $color = null,
    ): string {
        $this->asegurarApiKey();

        $timeout = (int) config('services.gemini.timeout', 120);
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'.$this->model.':generateContent?key='.urlencode((string) $this->apiKey);

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $this->promptDescripcion($nombreProducto, $material, $color)],
                        ['inline_data' => ['mime_type' => $mime, 'data' => $imagenBase64]],
                    ],
                ],
            ],
        ];

        $response = $this->cliente($timeout)->post($url, $payload);

        if ($response->failed()) {
            throw new RuntimeException(
                'Gemini no pudo generar la descripcion (HTTP '.$response->status().'): '.$this->detalleError($response->body())
            );
        }

        $texto = collect($response->json('candidates.0.content.parts', []))
            ->map(fn (array $part) => $part['text'] ?? '')
            ->implode('');

        if (trim($texto) === '') {
            throw new RuntimeException('Gemini no devolvio texto de descripcion.');
        }

        return trim($texto);
    }

    protected function promptDescripcion(string $nombre, ?string $material, ?string $color): string
    {
        $detalles = collect(array_filter([
            $material !== null && $material !== '' ? 'material: '.$material : null,
            $color !== null && $color !== '' ? 'color: '.$color : null,
        ]))->implode(', ');

        return implode(' ', [
            'Eres copywriter de una tienda de artesanias peruanas.',
            'Observa la imagen del producto "'.$nombre.'"'.($detalles !== '' ? ' ('.$detalles.')' : '').'.',
            'Redacta una descripcion comercial atractiva en espanol de 2 a 3 frases (entre 60 y 120 palabras).',
            'Destaca la calidad, la textura, la calidez, el color y el origen artesanal andino.',
            'No inventes precios, tallas ni datos que no sean visibles.',
            'Devuelve unicamente el texto de la descripcion, sin titulos ni comillas.',
        ]);
    }

    /**
     * Viste el maniqui con la prenda. Devuelve ['data' => base64, 'mime' => tipo].
     *
     * Reintenta cuando Google responde con saturacion (429/5xx), cuando corta la
     * conexion o cuando devuelve solo texto sin imagen, que es el fallo mas comun
     * del modelo de imagen. Todo dentro de un presupuesto de tiempo para no pasar
     * el limite de ejecucion de PHP.
     *
     * @param  array{producto?: string, categoria?: string, material?: string, color?: string, maniqui?: string, maniqui_descripcion?: string}  $contexto
     * @return array{data: string, mime: string}
     */
    public function generarImagenManiqui(
        string $prendaBase64,
        string $prendaMime,
        string $maniquiBase64,
        string $maniquiMime,
        array $contexto = [],
    ): array {
        $this->asegurarApiKey();

        $model = config('services.gemini.model_image', 'gemini-3.1-flash-image');
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'.$model.':generateContent?key='.urlencode((string) $this->apiKey);

        // Cada imagen va precedida de una etiqueta: asi el modelo no confunde
        // cual es la prenda y cual el maniqui (antes se le pedia "la primera" y "la segunda").
        $payload = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        ['text' => 'IMAGE A - GARMENT (the product to sell):'],
                        ['inline_data' => ['mime_type' => $prendaMime, 'data' => $prendaBase64]],
                        ['text' => 'IMAGE B - MANNEQUIN (the base photo to edit):'],
                        ['inline_data' => ['mime_type' => $maniquiMime, 'data' => $maniquiBase64]],
                        ['text' => $this->promptComposicionManiqui($contexto)],
                    ],
                ],
            ],
            'generationConfig' => [
                'responseModalities' => ['TEXT', 'IMAGE'],
                'temperature' => 0.4,
            ],
        ];

        $intentos = max(1, (int) config('services.gemini.image_attempts', 3));
        $limite = microtime(true) + (int) config('services.gemini.image_budget', 150);
        $ultimoError = 'Gemini no devolvio datos de imagen en la respuesta.';

        for ($intento = 1; $intento <= $intentos; $intento++) {
            $restante = (int) floor($limite - microtime(true));
            if ($restante < 20) {
                break;
            }

            try {
                $timeout = min((int) config('services.gemini.timeout', 120), $restante);
                $response = $this->cliente($timeout)->post($url, $payload);
            } catch (ConnectionException $e) {
                $ultimoError = 'No se pudo conectar con Gemini o tardo demasiado: '.$e->getMessage();
                $this->esperarAntesDeReintentar($intento);

                continue;
            }

            if ($response->failed()) {
                $ultimoError = 'Gemini no pudo generar la imagen (HTTP '.$response->status().'): '.$this->detalleError($response->body());

                // 400/401/403/404 no se arreglan reintentando (clave, modelo o imagen invalida).
                if (! in_array($response->status(), [408, 429, 500, 502, 503, 504], true)) {
                    throw new RuntimeException($ultimoError);
                }

                $this->esperarAntesDeReintentar($intento, $response->status() === 429 ? 6 : 2);

                continue;
            }

            $bloqueo = $response->json('promptFeedback.blockReason');
            if ($bloqueo) {
                throw new RuntimeException(
                    'Google bloqueo la solicitud por sus filtros de seguridad ('.$bloqueo.'). Prueba con otra foto de la prenda.'
                );
            }

            $textoModelo = '';
            foreach ($response->json('candidates.0.content.parts', []) as $part) {
                $inline = $part['inlineData'] ?? $part['inline_data'] ?? null;
                if (! empty($inline['data'])) {
                    return [
                        'data' => $inline['data'],
                        'mime' => $inline['mimeType'] ?? $inline['mime_type'] ?? 'image/png',
                    ];
                }
                $textoModelo .= $part['text'] ?? '';
            }

            $motivo = (string) $response->json('candidates.0.finishReason', '');
            $ultimoError = 'Gemini no devolvio imagen'
                .($motivo !== '' && $motivo !== 'STOP' ? ' (motivo: '.$motivo.')' : '')
                .($textoModelo !== '' ? '. Respuesta: '.mb_substr(trim($textoModelo), 0, 200) : '.');

            Log::warning('Gemini respondio sin imagen, reintentando', [
                'intento' => $intento,
                'finish_reason' => $motivo,
                'texto' => mb_substr($textoModelo, 0, 200),
            ]);
        }

        throw new RuntimeException($ultimoError.' Intenta de nuevo en un momento.');
    }

    protected function esperarAntesDeReintentar(int $intento, int $base = 2): void
    {
        sleep(min($base * $intento, 10));
    }

    /**
     * @param  array<string, string|null>  $contexto
     */
    protected function promptComposicionManiqui(array $contexto = []): string
    {
        $datos = collect([
            'Product name' => $contexto['producto'] ?? null,
            'Category' => $contexto['categoria'] ?? null,
            'Material' => $contexto['material'] ?? null,
            'Color' => $contexto['color'] ?? null,
            'Mannequin' => trim(($contexto['maniqui'] ?? '').' '.($contexto['maniqui_descripcion'] ?? '')) ?: null,
        ])->filter(fn ($v) => $v !== null && trim((string) $v) !== '')
            ->map(fn ($v, $k) => '- '.$k.': '.trim((string) $v))
            ->implode("\n");

        return implode("\n", array_filter([
            'TASK: Edit IMAGE B so the mannequin is wearing the exact garment shown in IMAGE A.',
            'This is a product photo for an online store of handmade Peruvian alpaca garments, so the garment must look exactly like the real one the customer will receive.',
            $datos !== '' ? "PRODUCT INFO:\n".$datos : null,
            'GARMENT FIDELITY (most important):',
            '- Copy the garment from IMAGE A exactly: same type of garment, same colors and shades, same patterns, stripes, motifs and their position, same knit texture, neckline, sleeves, length, buttons, zippers, fringes and trims.',
            '- Do not redesign, simplify, recolor, mirror or "improve" the garment. Do not add or remove any detail, pocket, print or decoration.',
            '- Ignore everything in IMAGE A that is not the garment: hands, people, hangers, tables, floors, other clothes, tags and background.',
            '- If part of the garment is folded or hidden in IMAGE A, complete it consistently with the visible parts.',
            'MANNEQUIN AND FIT:',
            '- Keep the same mannequin from IMAGE B: same body shape, pose, size, color, camera angle and framing. Do not turn it into a real person and do not add a head, face or limbs it does not have.',
            '- Replace any clothing the mannequin already wears with this garment. Dress it only with this garment; do not add extra clothes or accessories.',
            '- The garment must fit naturally at a realistic scale for this mannequin, with natural folds, drape and contact shadows, as if it were physically worn.',
            '- If the garment is an accessory (scarf, hat, gloves, poncho, shawl), place it where it is normally worn.',
            'PHOTO STYLE:',
            '- Photorealistic e-commerce catalog photo, the whole garment visible and centered, sharp focus on the fabric texture.',
            '- Plain clean light neutral background, soft even studio lighting, true-to-life colors (no color filters or strong shadows).',
            '- No text, logos, watermarks, borders or collage. Output exactly one image.',
        ]));
    }

    /**
     * Cliente HTTP para Gemini. Se fuerza IPv4: desde el VPS, Google rechaza
     * con 403 las peticiones que salen por IPv6, mientras que por IPv4 responden bien.
     */
    protected function cliente(int $timeout): PendingRequest
    {
        return Http::timeout($timeout)->withOptions(['force_ip_resolve' => 'v4']);
    }

    /**
     * Resume el cuerpo de error de Google sin volcar HTML al usuario.
     */
    protected function detalleError(string $body): string
    {
        $limpio = trim($body);
        if (str_starts_with($limpio, '<')) {
            return 'Google rechazo la conexion (respuesta HTML).';
        }

        return mb_substr($limpio, 0, 300);
    }

    protected function asegurarApiKey(): void
    {
        if (empty($this->apiKey)) {
            throw new RuntimeException(
                'GEMINI_API_KEY no configurada. Agrega la key en .env antes de usar el modulo IA.'
            );
        }
    }

    protected function stub(string $metodo, array $payload): string
    {
        // TODO: implementar integracion real de texto con Gemini.
        throw new RuntimeException(
            'GeminiService::'.$metodo.'() aun no implementado. Configura GEMINI_API_KEY e implementa la llamada.'
        );
    }
}
