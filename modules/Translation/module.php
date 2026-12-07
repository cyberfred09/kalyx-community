<?php
/**
 * Módulo opcional «Traducción asistida» (docs/diseno/traduccion-asistida.md, ML-d).
 * Viene desactivado: se activa en Ajustes → Módulos. No instala nada en el servidor.
 */
declare(strict_types=1);

use Kalyx\Core\Container;
use Kalyx\Core\Database\Connection;
use Kalyx\Core\Http\HttpsClient;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\Crypto;
use Kalyx\Domain\Site\SiteSettings;
use Modules\Translation\Domain\Http;
use Modules\Translation\Domain\TranslationSettings;
use Kalyx\Core\Router\Router;
use Kalyx\Domain\Page\AutoTranslation;
use Modules\Translation\Admin\TranslationController;
use Modules\Translation\Admin\TranslationPageController;
use Modules\Translation\Domain\TranslationService;

defined('KALYX_ENTRY') || exit;

return [
    'name' => 'translation',
    'label' => /* @t */ 'Traducción asistida',
    'description' => \Kalyx\Core\Edition::has('paid_translation')
        ? /* @t */ 'Traduce automáticamente las páginas a los otros idiomas del sitio con MyMemory (sin clave), DeepL, Microsoft Translator, un modelo de IA (Claude u OpenAI) o el traductor del navegador. El resultado es siempre un borrador para revisar.'
        : /* @t */ 'Traduce automáticamente las páginas a los otros idiomas del sitio con MyMemory (sin clave) o el traductor del navegador. El resultado es siempre un borrador para revisar.',
    'optional' => true,
    'group' => 'languages',
    'settings' => '/admin/translation',
    // Uso de IA (ADR-0045): la conexión se elige en Ajustes → Inteligencia artificial.
    // En Community no hay traducción con IA (ADR-0059).
    'ai_uses' => \Kalyx\Core\Edition::has('paid_translation') ? [
        'translation' => [/* @t */ 'Traducción', /* @t */ 'Traducción asistida de páginas y bloques.'],
    ] : [],

    'services' => static function (Container $c): void {
        $c->set(TranslationSettings::class, static fn (Container $c): TranslationSettings => new TranslationSettings(
            $c->get(SiteSettings::class), $c->get(Crypto::class), $c->get(Connection::class), $c->get(AuditTrail::class), new HttpsClient(Http::HOSTS),
            $c->get(\Kalyx\Domain\Ai\AiService::class),
        ));
        $c->get(AutoTranslation::class)->provide('translation', static fn () => $c->get(TranslationService::class));
    },

    'admin' => static function (Router $r): void {
        $r->get('/translation', [TranslationController::class, 'index'], 'admin.translation')->can('translation.configure');
        $r->post('/translation', [TranslationController::class, 'save'])->can('translation.configure');
        $r->post('/translation/test', [TranslationController::class, 'test'])->can('translation.configure');
        // Editor: «Volver a traducir toda la página» (proveedor configurado o traductor del navegador).
        $r->post('/translation/pages/{id:\d+}/retranslate', [TranslationPageController::class, 'retranslate'])->can('page.edit');
        $r->post('/translation/pages/{id:\d+}/block', [TranslationPageController::class, 'block'])->can('page.edit');
        $r->post('/translation/parts/{id:\d+}/block', [TranslationPageController::class, 'partBlock'])->can('layout.manage');
        $r->post('/translation/pages/{id:\d+}/job', [TranslationPageController::class, 'job'])->can('page.edit');
        $r->post('/translation/pages/{id:\d+}/apply', [TranslationPageController::class, 'apply'])->can('page.edit');
    },

    'permissions' => [
        'translation.configure' => [/* @t */ 'Configurar la traducción asistida (proveedor y claves)', []],
    ],
];
