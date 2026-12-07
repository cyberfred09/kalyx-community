<?php
declare(strict_types=1);

namespace Kalyx\Domain\Knowledge;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\I18n\Translator;
use Kalyx\Core\Modules\ModuleRegistry;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Domain\Layout\LayoutValidator;
use Kalyx\Domain\Layout\RenderContext;
use Kalyx\Domain\Layout\Widget\WidgetRegistry;
use Kalyx\Domain\Post\PostKind;
use Kalyx\Domain\Post\PostLayout;
use Kalyx\Domain\Post\PostQuery;
use Kalyx\Domain\Post\PostService;
use Kalyx\Domain\Site\PublicRoutes;
use Kalyx\Domain\Site\SiteLanguages;
use Kalyx\Domain\Site\SiteSettings;

defined('KALYX_ENTRY') || exit;

/**
 * Fuentes automáticas de la base de conocimiento (v3, V3-b2): colecciones del sistema que se
 * llenan solas con lo publicado en el sitio.
 * - 'pages': páginas publicadas, sin noindex ni acceso reservado (C12). De la región central se
 *   toman los widgets de contenido y se omiten los nodos reservados;
 * - 'catalog': productos publicados (por idioma), categorías y planes de membresía, si sus
 *   módulos están activos;
 * - 'posts' (v5, V5-c): entradas y noticias publicadas sin noindex, de los módulos activos.
 * Cada documento tiene un source_ref único y solo se reescribe si cambia (KnowledgeBase::syncSource).
 */
final class KnowledgeSources
{
    public const SOURCES = ['pages' => /* @t */ 'Páginas del sitio', 'catalog' => /* @t */ 'Catálogo', 'posts' => /* @t */ 'Entradas y noticias'];

    /** Widgets cuyo texto sirve para responder (el resto: menús, mapas, formularios, relojes…). */
    private const CONTENT_WIDGETS = ['heading', 'text', 'table', 'button', 'contact_info', 'banner'];

    public function __construct(
        private readonly Connection $db,
        private readonly KnowledgeBase $kb,
        private readonly AuditTrail $audit,
        private readonly SiteSettings $settings,
        private readonly SiteLanguages $languages,
        private readonly LayoutValidator $validator,
        private readonly WidgetRegistry $widgets,
        private readonly PublicRoutes $routes,
        private readonly ModuleRegistry $modules,
        private readonly PostQuery $posts,
    ) {
    }

    /** @return array<string, int> fuente => id de su colección (solo las activadas) */
    public function enabled(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT id, source FROM kb_collections WHERE source IS NOT NULL') as $row) {
            $out[(string) $row['source']] = (int) $row['id'];
        }
        return $out;
    }

    /**
     * Activa una fuente: crea su colección (pública) y la llena.
     *
     * @param array<string, mixed> $actor
     * @return array{added: int, updated: int, removed: int, unchanged: int}
     */
    public function enable(array $actor, string $source, string $ip, string $ua): array
    {
        if (!isset(self::SOURCES[$source])) {
            throw new KnowledgeException([t('Fuente no válida.')]);
        }
        if (!isset($this->enabled()[$source])) {
            $id = $this->kb->saveCollection($actor, null, ['name' => t(self::SOURCES[$source]),
                'description' => t('Se actualiza sola con lo publicado en el sitio.')], $ip, $ua);
            $this->db->execute('UPDATE kb_collections SET source = ? WHERE id = ?', [$source, $id]);
        }
        return $this->sync($source, isset($actor['id']) ? (int) $actor['id'] : null, $ip, $ua)[$source];
    }

    /**
     * Sincroniza las fuentes activadas (o solo una). Una línea de auditoría por fuente, y solo
     * si algo cambió: la tarea periódica no llena el registro.
     *
     * @return array<string, array{added: int, updated: int, removed: int, unchanged: int}>
     */
    public function sync(?string $only = null, ?int $actorId = null, string $ip = '', string $ua = ''): array
    {
        $out = [];
        foreach ($this->enabled() as $source => $collectionId) {
            if ($only !== null && $only !== $source) {
                continue;
            }
            $docs = match ($source) {
                'pages' => $this->pages(),
                'posts' => $this->posts(),
                default => $this->catalog(),
            };
            $stats = ['added' => 0, 'updated' => 0, 'removed' => 0, 'unchanged' => 0];
            foreach ($docs as $ref => $doc) {
                $stats[$this->kb->syncSource($collectionId, $ref, $doc)]++;
            }
            $stats['removed'] = $this->kb->pruneSources($collectionId, array_keys($docs));
            if ($stats['added'] + $stats['updated'] + $stats['removed'] > 0) {
                $this->audit->record($actorId, 'knowledge.sources_synced', 'kb_collection', (string) $collectionId, ['source' => $source] + $stats, $ip, $ua);
            }
            $out[$source] = $stats;
        }
        return $out;
    }

    // ------------------------------------------------------------------ páginas

    /** @return array<string, array{type: string, title: string, markdown: string, locale: string, url: string}> */
    public function pages(): array
    {
        $active = $this->languages->all();
        $home = $this->settings->homePageId();
        $out = [];
        $rows = $this->db->select("SELECT id, title, slug, locale, translation_of, meta_seo, layout_structure FROM pages
            WHERE status = 'published' AND published_revision_id IS NOT NULL ORDER BY id");
        foreach ($rows as $row) {
            $locale = (string) $row['locale'];
            if (!array_key_exists($locale, $active)) {
                continue;
            }
            $seo = is_string($row['meta_seo']) ? json_decode($row['meta_seo'], true) : $row['meta_seo'];
            if (is_array($seo) && ($seo['noindex'] ?? false) === true) {
                continue;
            }
            try {
                $structure = LayoutValidator::decode(is_string($row['layout_structure']) ? $row['layout_structure'] : (string) json_encode($row['layout_structure']));
                $structure = $this->validator->pageLenient($structure)['structure'];
            } catch (\Throwable) {
                continue; // estructura ilegible: la página tampoco se puede mostrar
            }
            if (isset($structure['settings']['access'])) {
                continue; // página reservada (C12): no se cuenta a nadie
            }
            $html = '';
            foreach ($structure['regions']['center_body']['spaces'] ?? [] as $node) {
                $html .= $this->nodeHtml($node, $locale);
            }
            $markdown = trim(HtmlToMarkdown::convert('<body>' . $html . '</body>'));
            if ($markdown === '') {
                continue;
            }
            $title = (string) (is_array($seo) && is_string($seo['title'] ?? null) && $seo['title'] !== '' ? $seo['title'] : $row['title']);
            $isHome = $home !== null && ((int) $row['id'] === $home || (int) ($row['translation_of'] ?? 0) === $home);
            $out['page:' . (int) $row['id']] = ['type' => 'page', 'title' => $title, 'markdown' => '# ' . $title . "\n\n" . $markdown,
                'locale' => $locale, 'url' => $this->languages->path($locale, $isHome ? null : (string) $row['slug'])];
        }
        return $out;
    }

    // ------------------------------------------------------------------ entradas y noticias

    /**
     * Entradas y noticias publicadas (V5-c): título, fecha, resumen y el texto de los widgets de
     * contenido del cuerpo (sin los nodos reservados). Solo las de los módulos activos.
     *
     * @return array<string, array{type: string, title: string, markdown: string, locale: string, url: string}>
     */
    public function posts(): array
    {
        $kinds = array_values(array_filter([PostKind::POST, PostKind::NEWS], fn (string $k): bool => $this->modules->isActive(PostKind::module($k))));
        $active = $this->languages->all();
        $out = [];
        foreach ($this->posts->everything($kinds) as $post) {
            $locale = $post['locale'];
            if (!array_key_exists($locale, $active) || ($post['meta_seo']['noindex'] ?? false) === true) {
                continue;
            }
            try {
                $structure = $this->validator->pageLenient(PostLayout::page($post, $post['body']))['structure'];
            } catch (\Throwable) {
                continue;
            }
            $spaces = $structure['regions']['center_body']['spaces'] ?? [];
            array_shift($spaces); // la cabecera con el título: ya va como encabezado
            $html = '';
            foreach ($spaces as $node) {
                $html .= $this->nodeHtml($node, $locale);
            }
            $tr = $this->languages->translator($locale);
            $unix = PostService::unix($post['published_at']);
            $markdown = '# ' . $post['title'] . "\n\n"
                . $tr->t($post['kind'] === PostKind::NEWS ? /* @t */ 'Noticia publicada el {fecha}.' : /* @t */ 'Entrada publicada el {fecha}.', ['fecha' => $unix === null ? '' : gmdate('Y-m-d', $unix)]) . "\n\n"
                . ($post['excerpt'] !== '' ? $post['excerpt'] . "\n\n" : '')
                . trim(HtmlToMarkdown::convert('<body>' . $html . '</body>'));
            $out['post:' . $post['id']] = ['type' => 'post', 'title' => $post['title'], 'markdown' => $markdown,
                'locale' => $locale, 'url' => $this->routes->path(PostKind::module($post['kind']), $locale, $post['slug'])];
        }
        return $out;
    }

    /** @param array<string, mixed> $node */
    private function nodeHtml(array $node, string $locale): string
    {
        if (isset($node['access'])) {
            return ''; // contenido reservado (C12)
        }
        if (($node['type'] ?? '') === 'space') {
            $html = '';
            foreach ($node['children'] ?? [] as $child) {
                $html .= $this->nodeHtml($child, $locale);
            }
            return $html;
        }
        $name = (string) ($node['widget'] ?? '');
        $widget = in_array($name, self::CONTENT_WIDGETS, true) ? $this->widgets->get($name) : null;
        if ($widget === null) {
            return '';
        }
        $previous = Translator::current();
        Translator::use($this->languages->translator($locale));
        try {
            return '<div>' . $widget->render((array) ($node['props'] ?? []), (new RenderContext())->forPage(null, '', $locale)) . '</div>';
        } catch (\Throwable) {
            return '';
        } finally {
            Translator::use($previous);
        }
    }

    // ------------------------------------------------------------------ catálogo

    /** @return array<string, array{type: string, title: string, markdown: string, locale: string, url: string}> */
    public function catalog(): array
    {
        if (!$this->modules->isActive('catalog')) {
            return [];
        }
        $active = $this->languages->all();
        $categories = $this->categoryTranslations();
        $out = $this->productDocs(null);
        foreach ($categories as $id => $byLocale) {
            foreach ($byLocale as $locale => $c) {
                if (!array_key_exists((string) $locale, $active) || trim(strip_tags((string) $c['description'])) === '') {
                    continue; // una categoría sin descripción no aporta nada que no esté en sus productos
                }
                $out['category:' . $id . ':' . $locale] = ['type' => 'category', 'title' => (string) $c['name'],
                    'markdown' => '# ' . $c['name'] . "\n\n" . HtmlToMarkdown::convert('<body>' . (string) $c['description'] . '</body>'),
                    'locale' => (string) $locale, 'url' => $this->routes->path('shop', (string) $locale, 'category', (string) $c['slug'])];
            }
        }
        if ($this->modules->isActive('membership')) {
            $currency = $this->currency();
            $plans = $this->db->select('SELECT id, name, description, price_minor, duration_days, is_free FROM membership_plans WHERE is_on_sale = TRUE ORDER BY position, id');
            $translations = [];
            foreach ($this->db->select('SELECT plan_id, locale, name, description FROM membership_plan_translations') as $t) {
                $translations[(int) $t['plan_id']][(string) $t['locale']] = $t;
            }
            foreach ($plans as $plan) {
                foreach ($active as $locale => $_) {
                    $t = $locale === '' ? $plan : ($translations[(int) $plan['id']][$locale] ?? null);
                    if ($t === null) {
                        continue;
                    }
                    $tr = $this->languages->translator((string) $locale);
                    $free = in_array($plan['is_free'], [true, 1, '1', 't'], true);
                    $md = '# ' . $t['name'] . "\n\n" . trim(HtmlToMarkdown::convert('<body>' . (string) $t['description'] . '</body>')) . "\n\n"
                        . ($free ? $tr->t('Gratis') : $tr->t('Precio: {precio}', ['precio' => self::money((int) $plan['price_minor'], $currency, (string) $locale)]))
                        . ($plan['duration_days'] !== null ? ' · ' . $tr->t('{n, plural, one {1 día} other {{n} días}}', ['n' => (int) $plan['duration_days']]) : '') . "\n";
                    $out['plan:' . (int) $plan['id'] . ':' . $locale] = ['type' => 'plan', 'title' => (string) $t['name'], 'markdown' => $md,
                        'locale' => (string) $locale, 'url' => $this->routes->path('memberships', (string) $locale)];
                }
            }
        }
        return $out;
    }

    /**
     * Fichas de producto publicadas que coinciden con un nombre o un SKU (herramienta
     * product_datasheet del asistente, V3-c): en el idioma pedido o, si no lo tiene, en el
     * principal. Solo productos publicados y con el módulo de catálogo activo.
     *
     * @return list<array{type: string, title: string, markdown: string, locale: string, url: string}>
     */
    public function datasheets(string $query, string $locale, int $limit = 3): array
    {
        $query = trim(mb_strtolower($query));
        if ($query === '' || mb_strlen($query) > 120 || !$this->modules->isActive('catalog')) {
            return [];
        }
        $like = '%' . strtr($query, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
        $ids = array_map('intval', array_column($this->db->select("SELECT DISTINCT p.id FROM products p
            JOIN product_translations t ON t.product_id = p.id LEFT JOIN product_variants v ON v.product_id = p.id
            WHERE p.is_published = TRUE AND (LOWER(t.title) LIKE ? OR LOWER(t.slug) LIKE ? OR LOWER(v.sku) = ?) ORDER BY p.id LIMIT " . max(1, min($limit, 5)),
            [$like, $like, $query]), 'id'));
        if ($ids === []) {
            return [];
        }
        $docs = $this->productDocs($ids);
        $out = [];
        foreach ($ids as $id) {
            $doc = $docs["product:{$id}:{$locale}"] ?? $docs["product:{$id}:"] ?? null;
            if ($doc !== null) {
                $out[] = $doc;
            }
        }
        return $out;
    }

    private function currency(): string
    {
        $config = $this->settings->get('shop.config');
        return is_array($config) && is_string($config['currency'] ?? null) ? $config['currency'] : 'EUR';
    }

    /** @return array<int, array<string, array<string, mixed>>> category_id => locale => fila */
    private function categoryTranslations(): array
    {
        $categories = [];
        foreach ($this->db->select('SELECT category_id, locale, name, slug, description FROM category_translations ORDER BY category_id') as $c) {
            $categories[(int) $c['category_id']][(string) $c['locale']] = $c;
        }
        return $categories;
    }

    /**
     * Documentos de los productos publicados (todos o los de $ids), uno por idioma activo.
     *
     * @param list<int>|null $ids
     * @return array<string, array{type: string, title: string, markdown: string, locale: string, url: string}>
     */
    private function productDocs(?array $ids): array
    {
        $out = [];
        $active = $this->languages->all();
        $currency = $this->currency();
        $categories = $this->categoryTranslations();
        $in = $ids === null ? '' : ' AND p.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        $products = $this->db->select('SELECT p.id, p.kind, p.tax_included, t.locale, t.title, t.slug, t.description
            FROM products p JOIN product_translations t ON t.product_id = p.id WHERE p.is_published = TRUE' . $in . ' ORDER BY p.id, t.locale', $ids ?? []);
        $productCats = [];
        foreach ($this->db->select('SELECT product_id, category_id FROM product_category') as $pc) {
            $productCats[(int) $pc['product_id']][] = (int) $pc['category_id'];
        }
        foreach ($products as $p) {
            $locale = (string) $p['locale'];
            if (!array_key_exists($locale, $active)) {
                continue;
            }
            $tr = $this->languages->translator($locale);
            $variants = $this->db->select('SELECT v.sku, COALESCE(vt.name, v.name) AS name, v.price_minor, v.stock FROM product_variants v
                LEFT JOIN product_variant_translations vt ON vt.variant_id = v.id AND vt.locale = ?
                WHERE v.product_id = ? AND v.is_active = TRUE ORDER BY v.position, v.id', [$locale, (int) $p['id']]);
            $md = '# ' . $p['title'] . "\n\n";
            $cats = array_filter(array_map(static fn (int $id): string => (string) ($categories[$id][$locale]['name'] ?? $categories[$id]['']['name'] ?? ''), $productCats[(int) $p['id']] ?? []));
            if ($cats !== []) {
                $md .= $tr->t('Categorías: {lista}', ['lista' => implode(', ', $cats)]) . "\n\n";
            }
            $description = trim(HtmlToMarkdown::convert('<body>' . (string) $p['description'] . '</body>'));
            $md .= $description !== '' ? $description . "\n\n" : '';
            if ($variants !== []) {
                $md .= '## ' . $tr->t('Precios y disponibilidad') . "\n\n";
                foreach ($variants as $v) {
                    $stock = $v['stock'] === null ? $tr->t('disponible') : ((int) $v['stock'] > 0 ? $tr->t('disponible') : $tr->t('agotado'));
                    $md .= '- ' . ((string) $v['name'] !== '' ? $v['name'] . ' · ' : '') . 'SKU ' . $v['sku'] . ': ' . self::money((int) $v['price_minor'], $currency, $locale)
                        . ($p['tax_included'] === false || $p['tax_included'] === 0 || $p['tax_included'] === '0' || $p['tax_included'] === 'f' ? ' + ' . $tr->t('impuestos') : '')
                        . ' · ' . $stock . "\n";
                }
            }
            $out['product:' . (int) $p['id'] . ':' . $locale] = ['type' => 'product', 'title' => (string) $p['title'], 'markdown' => $md,
                'locale' => $locale, 'url' => $this->routes->path('shop', $locale, (string) $p['slug'])];
        }
        return $out;
    }

    private static function money(int $minor, string $currency, string $locale): string
    {
        $english = str_starts_with($locale, 'en');
        return number_format($minor / 100, 2, $english ? '.' : ',', $english ? ',' : '.') . ' ' . $currency;
    }
}
