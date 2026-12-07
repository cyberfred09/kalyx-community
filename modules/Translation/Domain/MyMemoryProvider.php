<?php
declare(strict_types=1);

namespace Modules\Translation\Domain;

defined('KALYX_ENTRY') || exit;

/**
 * MyMemory (Translated): sin clave. Solo texto plano y como mucho 500 bytes por petición: el
 * HTML se traduce nodo a nodo de texto (HtmlText) y los textos largos, por frases.
 * Con un correo de contacto el cupo diario sube de unos 5.000 a 50.000 caracteres.
 */
final class MyMemoryProvider implements Provider
{
    private const URL = 'https://api.mymemory.translated.net/get';
    private const MAX_BYTES = 450;

    public function __construct(private readonly Http $http, private readonly string $email = '')
    {
    }

    public function name(): string
    {
        return 'mymemory';
    }

    public function label(): string
    {
        return 'MyMemory';
    }

    public function external(): bool
    {
        return true;
    }

    public function translate(array $items, string $from, string $to): array
    {
        $cache = [];
        $one = function (string $text) use ($from, $to, &$cache): string {
            return $cache[$text] ??= $this->plain($text, $from, $to);
        };
        return array_map(static fn (array $i): string => $i['html'] ? HtmlText::map($i['text'], $one) : $one($i['text']), $items);
    }

    /** Texto plano de cualquier longitud: por trozos que respetan las frases. */
    private function plain(string $text, string $from, string $to): string
    {
        if (preg_match('/\p{L}/u', $text) !== 1) {
            return $text;
        }
        // Se conservan los espacios de los extremos (separan de las etiquetas vecinas).
        preg_match('/^(\s*)(.*?)(\s*)$/su', $text, $m);
        $out = [];
        foreach (self::chunks($m[2]) as $chunk) {
            $out[] = $this->request($chunk, $from, $to);
        }
        $joined = implode(' ', $out);
        // MyMemory a veces separa la puntuación («today .»): se quita si el original no lo hacía.
        if (preg_match('/\s[.,;:!?…]/u', $m[2]) !== 1) {
            $joined = (string) preg_replace('/\s+([.,;:!?…])/u', '$1', $joined);
        }
        return $m[1] . $joined . $m[3];
    }

    /** @return list<string> */
    public static function chunks(string $text): array
    {
        $parts = preg_split('/(?<=[.!?…;:])\s+/u', $text) ?: [$text];
        $out = [];
        $cur = '';
        foreach ($parts as $part) {
            while (strlen($part) > self::MAX_BYTES) { // frase larguísima: se corta por palabras
                $cut = mb_strcut($part, 0, self::MAX_BYTES, 'UTF-8');
                $space = mb_strrpos($cut, ' ');
                $cut = $space !== false && $space > 0 ? mb_substr($cut, 0, $space) : $cut;
                $out[] = $cut;
                $part = ltrim(substr($part, strlen($cut)));
            }
            if ($cur !== '' && strlen($cur) + 1 + strlen($part) > self::MAX_BYTES) {
                $out[] = $cur;
                $cur = '';
            }
            $cur = $cur === '' ? $part : $cur . ' ' . $part;
        }
        if ($cur !== '') {
            $out[] = $cur;
        }
        return $out;
    }

    private function request(string $text, string $from, string $to): string
    {
        $query = ['q' => $text, 'langpair' => $from . '|' . $to];
        if ($this->email !== '') {
            $query['de'] = $this->email;
        }
        $res = $this->http->json('GET', self::URL . '?' . http_build_query($query));
        $json = is_array($res['json']) ? $res['json'] : [];
        $status = (int) ($json['responseStatus'] ?? $res['status']);
        $translated = $json['responseData']['translatedText'] ?? null;
        if ($res['status'] !== 200 || $status !== 200 || !is_string($translated)) {
            if ($status === 429 || ($json['quotaFinished'] ?? false) === true) {
                throw new TranslationException(t('MyMemory: se ha agotado el cupo diario. Añade un correo de contacto en la configuración (sube el cupo) o prueba mañana.'));
            }
            throw Http::fail($status ?: $res['status'], $this->label());
        }
        // MyMemory devuelve el texto con entidades HTML en algunos casos.
        return html_entity_decode($translated, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public function test(): void
    {
        $this->request('Hola', 'es', 'en');
    }
}
