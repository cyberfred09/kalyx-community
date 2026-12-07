<?php
declare(strict_types=1);

namespace Modules\Translation\Domain;

use Kalyx\Core\I18n\Translator;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\RateLimiter;
use Kalyx\Domain\Page\AutoTranslator;
use Kalyx\Domain\Page\PageException;
use Kalyx\Domain\Page\PageRepository;
use Kalyx\Domain\Page\PageService;
use Kalyx\Domain\Site\SiteLanguages;

defined('KALYX_ENTRY') || exit;

/**
 * Traduce páginas (A5, A6): extrae los textos, los traduce con el proveedor configurado o los
 * recibe ya traducidos del navegador, valida el resultado como cualquier guardado del editor y
 * crea una revisión «pendiente de revisar». Nunca publica. Si algo falla, el borrador no cambia.
 *
 * - translatePage(): «Copiar y traducir» (la fuente es el propio borrador recién copiado).
 * - retranslate(): «Volver a traducir toda la página» en el editor (la fuente es la página original del grupo).
 * - browserJob() / applyBrowser(): lo mismo, traducido en el navegador de quien edita.
 */
final class TranslationService implements AutoTranslator
{
    public const MAX_CHARS = 50_000;
    public const PER_HOUR = 20;
    public const NOTE = /* @t */ 'Traducción automática ({proveedor}): pendiente de revisar';
    public const BROWSER = /* @t */ 'Traductor del navegador';

    public function __construct(
        private readonly PageService $pages,
        private readonly PageRepository $repository,
        private readonly ContentExtractor $extractor,
        private readonly TranslationSettings $settings,
        private readonly SiteLanguages $languages,
        private readonly RateLimiter $limiter,
        private readonly AuditTrail $audit,
        private readonly Translator $translator,
    ) {
    }

    public function providerLabel(): string
    {
        return $this->settings->provider()->label();
    }

    public function editorConfig(array $page, \Closure $url): ?array
    {
        $id = (int) $page['id'];
        $pageLang = $this->languages->languageOf((string) ($page['locale'] ?? ''));
        // Idiomas instalados, el de la página primero (el bloque se traduce entre cualquiera de ellos).
        $languages = $this->translator->locales();
        $languages = [$pageLang => $languages[$pageLang] ?? $pageLang] + $languages;
        $config = [
            'provider' => $this->providerLabel(),
            'pageLang' => $pageLang,
            'providers' => $this->settings->available(),
            'languages' => $languages,
            'block' => $url("/admin/translation/pages/{$id}/block"),
        ];
        // «Volver a traducir toda la página»: solo en una traducción, desde su original.
        $source = $page['translation_of'] !== null && $this->languages->isMultilingual() ? $this->repository->findById((int) $page['translation_of']) : null;
        if ($source !== null) {
            $config += [
                'from' => $this->languages->languageOf((string) $source['locale']),
                'to' => $pageLang,
                'sourceName' => $this->languages->name((string) $source['locale']),
                'retranslate' => $url("/admin/translation/pages/{$id}/retranslate"),
                'job' => $url("/admin/translation/pages/{$id}/job"),
                'apply' => $url("/admin/translation/pages/{$id}/apply"),
            ];
        }
        return $config;
    }

    public function partEditorConfig(array $part, \Closure $url): array
    {
        $lang = $this->languages->languageOf((string) ($part['locale'] ?? ''));
        $languages = $this->translator->locales();
        return ['provider' => $this->providerLabel(), 'pageLang' => $lang, 'languages' => [$lang => $languages[$lang] ?? $lang] + $languages,
            'providers' => $this->settings->available(), 'block' => $url('/admin/translation/parts/' . (int) $part['id'] . '/block')];
    }

    public function translatePage(array $actor, int $pageId, string $from, string $ip, string $ua): void
    {
        $page = $this->page($pageId);
        $draft = $this->pages->draft($pageId);
        $this->run($actor, $page, $draft['structure'], $page, $this->languages->languageOf($from), $draft['revision_id'], null, $ip, $ua);
    }

    /**
     * Vuelve a traducir una traducción desde su original (estructura y textos de la original).
     *
     * @param array<string, mixed> $actor
     * @throws PageException 409 si el borrador cambió desde que se abrió el editor
     */
    public function retranslate(array $actor, int $pageId, int $baseRevision, string $ip, string $ua): void
    {
        [$page, $source, $structure] = $this->source($pageId, $baseRevision);
        $this->run($actor, $page, $structure, $source, $this->languages->languageOf((string) $source['locale']), $baseRevision, null, $ip, $ua);
    }

    /** Caracteres de texto de un bloque, como mucho. */
    public const MAX_BLOCK_CHARS = 10_000;

    /**
     * «Traducir este bloque»: traduce los textos que tiene ahora el bloque en el editor (aún sin
     * guardar) entre dos idiomas instalados, en cualquier página. Devuelve los textos para que el
     * editor los ponga sin guardar; al guardar pasan por la validación del editor. Solo se
     * envían las props que el widget declara traducibles.
     *
     * @param array<string, mixed> $actor
     * @param mixed $node el widget tal como está en el editor (type, widget, props)
     * @return array<string, string> ruta de la prop («text», «slides.0.heading») => traducción
     */
    public function translateBlock(array $actor, int $pageId, mixed $node, string $from, string $to, string $ip, string $ua, string $providerName = '', string $entity = 'page'): array
    {
        if ($entity === 'page') {
            $this->page($pageId); // una parte la comprueba su controlador
        }
        $installed = $this->translator->locales();
        if (!isset($installed[$from], $installed[$to]) || $from === $to) {
            throw new PageException([t('Elige dos idiomas distintos.')], 422);
        }
        if (!is_array($node) || !is_string($node['widget'] ?? null) || !is_array($node['props'] ?? null)) {
            throw new PageException([t('Este bloque no tiene textos que traducir.')], 422);
        }
        $segments = $this->extractor->extract(['n' => ['id' => 'w_block000', 'type' => 'widget', 'widget' => $node['widget'], 'props' => $node['props']]]);
        if ($segments === []) {
            throw new PageException([t('Este bloque no tiene textos que traducir.')], 422);
        }
        $chars = array_sum(array_map(static fn (array $s): int => mb_strlen($s['text']), $segments));
        if ($chars > self::MAX_BLOCK_CHARS) {
            throw new PageException([t('El bloque es demasiado largo para traducirlo de una vez ({n} caracteres; máx. {max}).', ['n' => $chars, 'max' => self::MAX_BLOCK_CHARS])], 422);
        }
        $limitKey = 'translation:user:' . (int) $actor['id'] . ':block';
        if ($this->limiter->tooManyAttempts($limitKey, self::PER_HOUR * 10)) {
            throw new PageException([t('Has llegado al límite de {n} traducciones por hora.', ['n' => self::PER_HOUR * 10])], 429);
        }
        // Proveedor elegido en el inspector: solo uno de los listos (lista cerrada); si no, el configurado.
        if ($providerName !== '' && !isset($this->settings->available()[$providerName])) {
            throw new PageException([t('Proveedor no válido.')], 422);
        }
        $this->limiter->hit($limitKey, 3600);
        $provider = $this->settings->provider($providerName !== '' ? $providerName : null, (int) $actor['id']);
        $translated = $this->translateWith($provider, array_values($segments), $from, $to);
        $out = [];
        foreach (array_keys($segments) as $n => $key) {
            $out[explode('|', $key, 2)[1]] = $translated[$n];
        }
        $this->audit->record($actor['id'] === null ? null : (int) $actor['id'], 'translation.performed', $entity, (string) $pageId,
            ['provider' => $provider->name(), 'from' => $from, 'to' => $to, 'block' => (string) $node['widget'], 'chars' => $chars, 'segments' => count($segments)], $ip, $ua);
        return $out;
    }

    /**
     * Textos que el navegador debe traducir: el HTML va troceado en nodos de texto (la API del
     * navegador solo traduce texto) y nunca salen enlaces ni atributos.
     *
     * @return array{from: string, to: string, revision: int, texts: array<string, string>}
     */
    public function browserJob(int $pageId, int $baseRevision): array
    {
        [$page, $source, $structure] = $this->source($pageId, $baseRevision);
        return [
            'from' => $this->languages->languageOf((string) $source['locale']),
            'to' => $this->languages->languageOf((string) $page['locale']),
            'revision' => $baseRevision,
            'texts' => self::flatten($this->segments($structure, $source)),
        ];
    }

    /**
     * Guarda lo que tradujo el navegador. Las claves deben ser exactamente las de browserJob().
     *
     * @param array<string, mixed> $actor
     * @param mixed $texts clave => texto traducido
     */
    public function applyBrowser(array $actor, int $pageId, int $baseRevision, mixed $texts, string $ip, string $ua): void
    {
        [$page, $source, $structure] = $this->source($pageId, $baseRevision);
        $expected = self::flatten($this->segments($structure, $source));
        if (!is_array($texts) || array_diff_key($texts, $expected) !== [] || array_diff_key($expected, $texts) !== []) {
            throw new PageException([t('Los textos traducidos no corresponden a la página.')], 422);
        }
        foreach ($expected as $k => $original) {
            if (!is_string($texts[$k]) || mb_strlen($texts[$k]) > 4 * mb_strlen($original) + 500) {
                throw new PageException([t('Los textos traducidos no corresponden a la página.')], 422);
            }
        }
        $this->run($actor, $page, $structure, $source, $this->languages->languageOf((string) $source['locale']), $baseRevision, $texts, $ip, $ua);
    }

    /**
     * Traduce todos los textos de una estructura (una parte: cabecera, pie, sidebar) y la
     * devuelve con los textos traducidos. Quien la guarda la valida como el editor.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $structure
     * @return array<string, mixed>
     */
    public function translateStructure(array $actor, array $structure, string $from, string $to, string $entity, int $id, string $ip, string $ua): array
    {
        $segments = $this->extractor->extract($structure);
        if ($segments === []) {
            return $structure;
        }
        $provider = $this->prepare($actor, $segments, $from, $to);
        $map = array_combine(array_keys($segments), $this->translateWith($provider, array_values($segments), $from, $to));
        $this->performed($actor, $provider, $from, $to, $segments, $entity, $id, $ip, $ua);
        return $this->extractor->apply($structure, $map);
    }

    /**
     * Traduce textos sueltos (las etiquetas de un menú). Mismo orden y número.
     *
     * @param array<string, mixed> $actor
     * @param list<string> $texts
     * @return list<string>
     */
    public function translateTexts(array $actor, array $texts, string $from, string $to, string $entity, int $id, string $ip, string $ua): array
    {
        $segments = [];
        foreach ($texts as $n => $text) {
            $segments['t|' . $n] = ['text' => $text, 'html' => false];
        }
        if ($segments === []) {
            return [];
        }
        $provider = $this->prepare($actor, $segments, $from, $to);
        $out = array_map(static fn (string $s): string => trim(strip_tags($s)), $this->translateWith($provider, array_values($segments), $from, $to));
        $this->performed($actor, $provider, $from, $to, $segments, $entity, $id, $ip, $ua);
        return $out;
    }

    public function translateWithProvider(?array $actor, array $segments, string $from, string $to, string $provider, string $entity, int $id, string $ip, string $ua): array
    {
        $segments = array_values(array_filter($segments, static fn (mixed $s): bool => is_array($s) && is_string($s['text'] ?? null)));
        if ($segments === []) {
            return [];
        }
        $installed = $this->translator->locales();
        if (!isset($installed[$from], $installed[$to]) || $from === $to) {
            throw new PageException([t('Elige dos idiomas distintos.')], 422);
        }
        $chars = array_sum(array_map(static fn (array $s): int => mb_strlen($s['text']), $segments));
        if ($chars > self::MAX_CHARS) {
            throw new PageException([t('La página es demasiado larga para traducirla de una vez ({n} caracteres; máx. {max}).', ['n' => $chars, 'max' => self::MAX_CHARS])], 422);
        }
        if ($actor !== null) {
            $limitKey = 'translation:user:' . (int) $actor['id'];
            if ($this->limiter->tooManyAttempts($limitKey, self::PER_HOUR)) {
                throw new PageException([t('Has llegado al límite de {n} traducciones por hora.', ['n' => self::PER_HOUR])], 429);
            }
            $this->limiter->hit($limitKey, 3600);
        }
        $name = isset($this->settings->available()[$provider]) ? $provider : 'mymemory';
        $p = $this->settings->provider($name, $actor !== null ? (int) $actor['id'] : null);
        $items = array_map(static fn (array $s): array => ['text' => (string) $s['text'], 'html' => ($s['html'] ?? false) === true], $segments);
        $out = $this->translateWith($p, $items, $from, $to);
        $this->performed($actor ?? ['id' => null], $p, $from, $to, $items, $entity, $id, $ip, $ua);
        return $out;
    }

    public function providers(): array
    {
        return $this->settings->available();
    }

    /**
     * Comprobaciones comunes (idiomas instalados, tamaño, límite por hora) y el proveedor.
     *
     * @param array<string, mixed> $actor
     * @param array<string, array{text: string, html: bool}> $segments
     */
    private function prepare(array $actor, array $segments, string $from, string $to): Provider
    {
        $installed = $this->translator->locales();
        if (!isset($installed[$from], $installed[$to]) || $from === $to) {
            throw new PageException([t('Elige dos idiomas distintos.')], 422);
        }
        $chars = array_sum(array_map(static fn (array $s): int => mb_strlen($s['text']), $segments));
        if ($chars > self::MAX_CHARS) {
            throw new PageException([t('La página es demasiado larga para traducirla de una vez ({n} caracteres; máx. {max}).', ['n' => $chars, 'max' => self::MAX_CHARS])], 422);
        }
        $limitKey = 'translation:user:' . (int) $actor['id'];
        if ($this->limiter->tooManyAttempts($limitKey, self::PER_HOUR)) {
            throw new PageException([t('Has llegado al límite de {n} traducciones por hora.', ['n' => self::PER_HOUR])], 429);
        }
        $this->limiter->hit($limitKey, 3600);
        return $this->settings->provider(null, (int) $actor['id']);
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, array{text: string, html: bool}> $segments
     */
    private function performed(array $actor, Provider $provider, string $from, string $to, array $segments, string $entity, int $id, string $ip, string $ua): void
    {
        $this->audit->record($actor['id'] === null ? null : (int) $actor['id'], 'translation.performed', $entity, (string) $id, ['provider' => $provider->name(), 'from' => $from, 'to' => $to,
            'chars' => array_sum(array_map(static fn (array $s): int => mb_strlen($s['text']), $segments)), 'segments' => count($segments)], $ip, $ua);
    }

    /**
     * El único camino hacia un proveedor: tope mensual, glosario, número de respuestas y el
     * error para el usuario.
     *
     * @param list<array{text: string, html: bool}> $items
     * @return list<string>
     */
    private function translateWith(Provider $provider, array $items, string $from, string $to): array
    {
        $chars = array_sum(array_map(static fn (array $s): int => mb_strlen($s['text']), $items));
        try {
            $this->settings->checkCap($provider->name(), $chars);
            $protected = $this->settings->glossary()->protect($items, $to);
            $translated = $provider->translate(array_map(static fn (array $i): array => ['text' => $i['text'], 'html' => $i['html']], $protected), $from, $to);
        } catch (TranslationException $e) {
            throw new PageException([$e->getMessage()], 502);
        }
        if (count($translated) !== count($items)) {
            throw new PageException([t('Respuesta inesperada de {proveedor}.', ['proveedor' => $provider->label()])], 502);
        }
        $this->settings->addUsage($provider->name(), $chars);
        return Glossary::restore($protected, $translated);
    }

    /** @return array<string, mixed> */
    private function page(int $pageId): array
    {
        $page = $this->repository->findById($pageId);
        if ($page === null) {
            throw new PageException([t('La página no existe.')], 404);
        }
        return $page;
    }

    /**
     * La traducción, su original y la estructura de la original.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function source(int $pageId, int $baseRevision): array
    {
        $page = $this->page($pageId);
        if ($page['translation_of'] === null || !$this->languages->isMultilingual()) {
            throw new PageException([t('Esta página no es una traducción.')], 422);
        }
        if ($page['draft_revision_id'] !== $baseRevision) {
            throw new PageException([t('La página ha cambiado desde que la abriste (otra persona o pestaña guardó antes).')], 409);
        }
        $source = $this->page((int) $page['translation_of']);
        return [$page, $source, $this->pages->draft((int) $source['id'])['structure']];
    }

    /**
     * Textos de la estructura y del título y SEO de $meta.
     *
     * @param array<string, mixed> $structure
     * @param array<string, mixed> $meta página de la que salen título y SEO
     * @return array<string, array{text: string, html: bool}>
     */
    private function segments(array $structure, array $meta): array
    {
        $segments = $this->extractor->extract($structure);
        $seo = is_array($meta['meta_seo']) ? $meta['meta_seo'] : [];
        foreach (['title' => (string) $meta['title'], 'seo_title' => (string) ($seo['title'] ?? ''), 'seo_description' => (string) ($seo['description'] ?? '')] as $k => $v) {
            if (preg_match('/\p{L}{2,}/u', $v) === 1) {
                $segments['meta|' . $k] = ['text' => $v, 'html' => false];
            }
        }
        return $segments;
    }

    /**
     * Texto plano por clave: un HTML se parte en sus nodos («clave#0», «clave#1»…).
     *
     * @param array<string, array{text: string, html: bool}> $segments
     * @return array<string, string>
     */
    private static function flatten(array $segments): array
    {
        $out = [];
        foreach ($segments as $k => $s) {
            if ($s['html']) {
                foreach (HtmlText::nodes($s['text']) as $n => $node) {
                    $out[$k . '#' . $n] = $node;
                }
            } else {
                $out[$k] = $s['text'];
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $page la página que se guarda
     * @param array<string, mixed> $structure estructura de partida (se le cambian solo los textos)
     * @param array<string, mixed> $meta página de la que salen título y SEO
     * @param array<string, string>|null $browser textos ya traducidos por el navegador (flatten)
     */
    private function run(array $actor, array $page, array $structure, array $meta, string $fromLang, int $baseRevision, ?array $browser, string $ip, string $ua): void
    {
        $pageId = (int) $page['id'];
        $toLang = $this->languages->languageOf((string) $page['locale']);
        if ($fromLang === $toLang) {
            throw new PageException([t('La página ya está en ese idioma.')]);
        }
        $limitKey = 'translation:user:' . (int) $actor['id'];
        if ($this->limiter->tooManyAttempts($limitKey, self::PER_HOUR)) {
            throw new PageException([t('Has llegado al límite de {n} traducciones por hora.', ['n' => self::PER_HOUR])], 429);
        }
        $segments = $this->segments($structure, $meta);
        $chars = array_sum(array_map(static fn (array $s): int => mb_strlen($s['text']), $segments));
        if ($chars > self::MAX_CHARS) {
            throw new PageException([t('La página es demasiado larga para traducirla de una vez ({n} caracteres; máx. {max}).', ['n' => $chars, 'max' => self::MAX_CHARS])], 422);
        }
        if ($segments === []) {
            throw new PageException([t('La página no tiene textos que traducir.')], 422);
        }
        $this->limiter->hit($limitKey, 3600);

        if ($browser !== null) {
            $map = [];
            foreach ($segments as $k => $s) {
                $map[$k] = $s['html']
                    ? HtmlText::replace($s['text'], array_values(array_filter($browser, static fn (string $key): bool => str_starts_with($key, $k . '#'), ARRAY_FILTER_USE_KEY)))
                    : $browser[$k];
            }
            [$name, $label] = ['browser', t(self::BROWSER)];
        } else {
            $provider = $this->settings->provider(null, (int) $actor['id']);
            $map = array_combine(array_keys($segments), $this->translateWith($provider, array_values($segments), $fromLang, $toLang));
            [$name, $label] = [$provider->name(), $provider->label()];
        }
        $content = array_filter($map, static fn (string $k): bool => !str_starts_with($k, 'meta|'), ARRAY_FILTER_USE_KEY);

        // La estructura pasa por la misma validación que el editor (HtmlSanitizer incluido).
        $this->pages->saveLayout($actor, $pageId, $this->extractor->apply($structure, $content), $baseRevision, t(self::NOTE, ['proveedor' => $label]), $ip, $ua);
        $seo = is_array($page['meta_seo']) ? $page['meta_seo'] : [];
        $text = static fn (string $k, string $fallback): string => trim(strip_tags($map['meta|' . $k] ?? $fallback));
        $title = $text('title', (string) $page['title']);
        $this->pages->updateMeta($actor, $pageId, [
            'title' => $title !== '' ? mb_substr($title, 0, 255) : (string) $page['title'],
            'slug' => (string) $page['slug'],
            'seo_title' => $text('seo_title', (string) ($seo['title'] ?? '')),
            'seo_description' => $text('seo_description', (string) ($seo['description'] ?? '')),
            'noindex' => (bool) ($seo['noindex'] ?? false),
        ], $ip, $ua);
        $this->audit->record($actor['id'] === null ? null : (int) $actor['id'], 'translation.performed', 'page', (string) $pageId,
            ['provider' => $name, 'from' => $fromLang, 'to' => $toLang, 'chars' => $chars, 'segments' => count($segments)], $ip, $ua);
    }
}
