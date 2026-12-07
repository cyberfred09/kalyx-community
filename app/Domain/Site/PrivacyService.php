<?php
declare(strict_types=1);

namespace Kalyx\Domain\Site;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Domain\Page\PageException;
use Kalyx\Domain\Page\PageRepository;
use Kalyx\Domain\Page\PageService;

defined('KALYX_ENTRY') || exit;

/**
 * Privacidad y cookies (ADR-0033): la página de la política (una página normal, editable con el
 * editor visual) y el aviso a los visitantes. El aviso solo se puede activar con la política
 * publicada. La elección del visitante se guarda en su navegador (localStorage), sin cookies.
 */
final class PrivacyService
{
    public const KEY = PrivacySettings::KEY;
    public const DEFAULT_BANNER = PrivacySettings::DEFAULT_BANNER;

    public function __construct(
        private readonly Connection $db,
        private readonly SiteSettings $settings,
        private readonly PrivacySettings $read,
        private readonly PageRepository $pages,
        private readonly PageService $pageService,
        private readonly AuditTrail $audit,
    ) {
    }

    /** @return array{page_id: int|null, banner: bool, banner_text: string} */
    public function get(): array
    {
        return $this->read->get();
    }

    /** @return array<string, mixed>|null */
    public function page(): ?array
    {
        return $this->read->page();
    }

    public function policyPath(): ?string
    {
        return $this->read->policyPath();
    }

    /**
     * Crea la página con el texto estándar (en borrador, para revisarla y publicarla). Si ya
     * existe, devuelve la que hay.
     *
     * @param array<string, mixed> $actor
     */
    public function createPolicy(array $actor, string $siteName, string $ip, string $ua, string $contactEmail = '', array $legal = []): int
    {
        if (($page = $this->page()) !== null) {
            return (int) $page['id'];
        }
        return $this->db->transaction(function () use ($actor, $siteName, $ip, $ua, $contactEmail, $legal): int {
            $content = PrivacyPolicy::content();
            $slug = $content['slug'];
            for ($i = 2; $this->pages->slugTaken($slug); $i++) {
                $slug = $content['slug'] . '-' . $i;
            }
            $id = $this->pageService->create($actor, ['title' => $content['title'], 'slug' => $slug, 'template' => 'blank'], $ip, $ua);
            $draft = (int) $this->pages->findById($id)['draft_revision_id'];
            $this->pageService->saveLayout($actor, $id, PrivacyPolicy::structure($siteName, $contactEmail, $legal), $draft, t('Texto estándar de la política'), $ip, $ua);
            $this->store($actor, ['page_id' => $id] + $this->get(), ['page_id' => [null, $id]], $ip, $ua);
            return $id;
        });
    }

    /** @param array<string, mixed> $actor */
    public function save(array $actor, bool $banner, string $text, string $ip, string $ua): void
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', mb_scrub(str_replace("\0", '', $text), 'UTF-8')));
        if (mb_strlen($text) > 400) {
            throw new PageException([t('El texto del aviso admite como máximo 400 caracteres.')]);
        }
        if ($banner && $this->policyPath() === null) {
            throw new PageException([t('Para mostrar el aviso, primero crea y publica la página de la política.')]);
        }
        $current = $this->get();
        $next = ['page_id' => $current['page_id'], 'banner' => $banner, 'banner_text' => $text];
        $diff = [];
        foreach (['banner', 'banner_text'] as $k) {
            if ($current[$k] !== $next[$k]) {
                $diff[$k] = [$current[$k], $next[$k]];
            }
        }
        if ($diff !== []) {
            $this->db->transaction(fn () => $this->store($actor, $next, $diff, $ip, $ua));
        }
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $value
     * @param array<string, mixed> $diff
     */
    private function store(array $actor, array $value, array $diff, string $ip, string $ua): void
    {
        $this->settings->set(self::KEY, ['page_id' => $value['page_id'], 'banner' => $value['banner'], 'banner_text' => $value['banner_text']], (int) $actor['id']);
        $this->audit->record((int) $actor['id'], 'settings.updated', 'setting', self::KEY, $diff, $ip, $ua);
    }
}
