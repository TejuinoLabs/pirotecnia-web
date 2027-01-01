<?php

namespace App\Services\Packages;

use App\Services\Commercial\Fixed;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;

/** Deterministic commercial extraction. Document prose never becomes executable instructions. */
final class PackageCatalogPdf
{
    public function read(string $path): array
    {
        try {
            $config = new Config;
            $config->setDecodeMemoryLimit(12 * 1024 * 1024);
            $config->setMaxNestingDepth(100);
            $document = (new Parser([], $config))->parseFile($path);
            $pages = $document->getPages();
            if (count($pages) > 30) {
                $this->invalid('El catálogo admite hasta 30 páginas.');
            }
            $text = implode("\n", array_map(fn ($page) => $page->getText(), $pages));
            if (strlen($text) > 250000) {
                $this->invalid('El texto del catálogo excede el límite de lectura.');
            }

            return $this->parse($text) + ['pages' => count($pages), 'cover_bytes' => app(CatalogPdfImage::class)->extract($document)];
        } catch (ValidationException $error) {
            throw $error;
        } catch (\Throwable $error) {
            $this->invalid('No se pudo leer el PDF. Usa un catálogo con texto seleccionable, sin contraseña y de hasta 5 MB. Los documentos escaneados requieren OCR previo.');
        }
    }

    public function parse(string $text): array
    {
        $text = str_replace(["\r\n", "\r", "\xc2\xa0"], ["\n", "\n", ' '], $text);
        $lines = array_values(array_filter(array_map(fn ($line) => Str::squish($line), explode("\n", $text)), fn ($line) => $line !== ''));
        $items = [];
        $current = null;
        $terms = [];
        $collectTerms = false;
        foreach ($lines as $line) {
            if (str_starts_with($line, '*')) {
                $collectTerms = true;
                $terms[] = $line;

                continue;
            }
            if ($collectTerms) {
                $terms[array_key_last($terms)] .= ' '.$line;

                continue;
            }
            if (preg_match('/^(?:¡?Somos expertos|Tel\.|RFC:|Pirosanrafael@)/iu', $line)) {
                $current = null;

                continue;
            }
            if (preg_match('/^(?:PAQUETE\s+|M[ÁA]QUINA\s+LANZA\s+)/u', $line)) {
                if (count($items) >= 50) {
                    $this->invalid('Importa hasta 50 servicios por archivo.');
                }
                $items[] = ['heading' => $line, 'lines' => []];
                $current = array_key_last($items);

                continue;
            }
            if ($current !== null) {
                $items[$current]['lines'][] = $line;
            }
        }
        if (! $items) {
            $this->invalid('No se identificaron servicios. Se esperan encabezados «PAQUETE …» o «MÁQUINA LANZA …» y precios con «Costo $…». No se agregó ningún registro.');
        }
        $result = [];
        $warnings = [];
        foreach ($items as $index => $item) {
            $heading = $item['heading'];
            $body = [];
            $prices = [];
            $links = [];
            $duration = null;
            foreach ($item['lines'] as $line) {
                if (! $body && ! $prices && preg_match('/^(?:CORAZ[ÓO]N|MARIPOSA|MET[ÁA]LICO)$/u', $line)) {
                    $heading .= ' '.$line;

                    continue;
                }
                if (preg_match('/^Costo\s*(.*?)\$\s*([\d,]+(?:\.\d{2})?)\s*$/iu', $line, $match)) {
                    $money = str_replace(',', '', $match[2]);
                    if (! preg_match('/^\d{1,8}(?:\.\d{2})?$/D', $money)) {
                        $this->invalid('Hay un precio fuera del rango admitido.');
                    }
                    $prices[] = ['label' => Str::squish($match[1]), 'cents' => Fixed::parse($money)];

                    continue;
                }
                if (preg_match('~https://[^\s<>]+~u', $line, $match)) {
                    $links[] = $match[0];

                    continue;
                }
                if (preg_match('/^[\d\s]+$/D', $line) && $links && str_contains($links[array_key_last($links)], 'facebook.com/')) {
                    $links[array_key_last($links)] .= preg_replace('/\s+/', '', $line);
                    $warnings[] = 'Se unió un enlace de Facebook dividido en líneas; verifica el enlace antes de compartir.';

                    continue;
                }
                if (preg_match('/(?:video|v[ií]deo|siguiente\s+link|siguiente\s+enlace)/iu', $line)) {
                    continue;
                }
                if (preg_match('/^duraci[oó]n\s+aproximada\s*[,;:]?\s*(?:de\s+)?(.+)$/iu', $line, $match)) {
                    $duration = rtrim($match[1], '. ');

                    continue;
                }
                if (preg_match('/^\d+(?::\d{2})?\s*(?:minutos?|segundos?)\s+aproximadamente/iu', $line)) {
                    $duration = preg_replace('/\s*\(.*$/u', '', $line);
                }
                if ($duration === null && preg_match('/\b(\d+(?::\d{1,2})?\s*(?:minutos?|segundos?))\b/iu', $line, $temporal)) {
                    $duration = $temporal[1];
                }
                $body[] = $line;
            }
            if (! $prices || ! $body) {
                $this->invalid('No se pudo identificar descripción y precio de «'.$heading.'». Revisa el formato; no se importarán servicios incompletos.');
            }
            $name = Str::title(preg_replace('/^PAQUETE\s+/u', '', $heading));
            $description = implode("\n", $body);
            $base = $prices[0]['cents'];
            if ($base <= 0) {
                $this->invalid('El precio de «'.$name.'» debe ser mayor a cero.');
            }
            $options = [];
            foreach (count($prices) > 1 ? $prices : [] as $price) {
                if ($price['label'] === '') {
                    $this->invalid('Un servicio tiene varios precios sin distinguir su variante.');
                }
                $options[] = ['key' => (string) Str::uuid(), 'kind' => 'variant', 'group' => 'Modalidad del servicio', 'name' => Str::title($price['label']), 'description' => null, 'price_delta' => Fixed::money($price['cents'] - $base), 'required' => true, 'active' => true];
            }
            $links = array_values(array_unique($links));
            foreach ($links as $link) {
                app(\App\Services\Website\Organizer\VideoUrl::class)->normalize($link);
            }
            $result[] = ['index' => $index, 'name' => $name, 'video_urls' => $links, 'content' => ['kind' => $options ? 'configurable' : 'standard', 'commercial' => ['name' => $name, 'summary' => Str::limit(Str::squish($description), 240, '…'), 'description' => $description, 'category' => 'Bodas y XV años', 'price' => Fixed::money($base), 'price_mode' => preg_match('/puede\s+variar|seg[uú]n\s+duraci[oó]n/iu', $description) ? 'from' : 'fixed', 'duration' => $duration, 'terms' => implode("\n", $terms), 'public_visible' => false, 'sort_order' => $index], 'requirements' => [['key' => (string) Str::uuid(), 'type' => 'generic', 'label' => 'Servicio contratado: '.$name, 'description' => $description, 'quantity' => null, 'unit' => null, 'references' => []]], 'options' => $options, 'internal_notes' => 'Requerimiento comercial importado. Asignar y validar productos reales por evento.']];
        }

        return ['items' => $result, 'terms' => implode("\n", $terms), 'warnings' => array_values(array_unique($warnings))];
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['document' => $message]);
    }
}
