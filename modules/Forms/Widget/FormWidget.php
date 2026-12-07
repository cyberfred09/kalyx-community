<?php
declare(strict_types=1);

namespace Modules\Forms\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;
use Kalyx\Domain\Layout\Widget\WidgetInterface;
use Kalyx\Domain\Site\PrivacySettings;
use Modules\Forms\Domain\FormRenderer;
use Modules\Forms\Domain\FormRepository;
use Modules\Forms\Domain\FormToken;
use Modules\Forms\Domain\SubmissionService;

defined('KALYX_ENTRY') || exit;

/**
 * Widget «Formulario» (F2): coloca en la página un formulario del módulo. El formulario se
 * diseña en el panel; aquí solo se elige cuál y el texto del botón.
 */
final class FormWidget implements WidgetInterface, \Kalyx\Domain\Layout\Widget\TranslatableWidget
{
    public function __construct(
        private readonly FormRepository $forms,
        private readonly FormToken $tokens,
        private readonly SubmissionService $submissions,
        private readonly PrivacySettings $privacy,
    ) {
    }

    public function name(): string
    {
        return 'form';
    }

    public function label(): string
    {
        return t('Formulario');
    }

    public function schema(): array
    {
        return [
            'form' => ['type' => 'ref', 'label' => t('Formulario'), 'source' => '/admin/forms/options', 'manage' => '/admin/forms'],
            'show_title' => ['type' => 'bool', 'label' => t('Mostrar el nombre del formulario como título'), 'default' => false],
            'submit_label' => ['type' => 'string', 'label' => t('Texto del botón (si se deja vacío, el del formulario)'), 'max' => 60, 'default' => ''],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $form = isset($props['form']) ? $this->forms->find((int) $props['form']) : null;
        if ($form === null || ($form['status'] === 'draft' && !$context->editor)) {
            if (!$context->editor) {
                return '';
            }
            return '<div class="k-image-empty">' . Escaper::html($form === null && isset($props['form'])
                ? t('El formulario ya no existe: elige otro en el inspector.')
                : (isset($props['form']) ? '' : t('Elige un formulario en el inspector (se crean en Formularios, en el panel).'))) . '</div>'
                . ($form !== null ? FormRenderer::render($form, ['preview' => true, 'title' => $props['show_title'], 'submit_label' => $props['submit_label']]) : '');
        }
        $policy = $this->privacy->policyPath($context->locale);
        $base = ['title' => $props['show_title'], 'submit_label' => $props['submit_label'], 'privacy_url' => $policy !== null ? $context->url($policy) : null];
        if ($context->editor) {
            return ($form['status'] === 'draft' ? '<p class="k-form-draft">' . Escaper::html(t('Borrador: no se verá hasta que lo publiques en Formularios.')) . '</p>' : '')
                . FormRenderer::render($form, $base + ['preview' => true]);
        }
        $closed = $this->submissions->closedReason($form);
        return FormRenderer::render($form, $base + [
            'action' => $context->url('/forms/' . (int) $form['id'] . '/enviar'),
            'token' => $this->tokens->issue((int) $form['id'], (int) $form['current_version_id']),
            'version_id' => (int) $form['current_version_id'],
            'closed' => $closed,
        ]);
    }

    public function declarations(array $props): array
    {
        return [];
    }

    public function styleGroups(): array
    {
        return ['size', 'spacing', 'position', 'color', 'typography', 'layer'];
    }

    public function assets(): array
    {
        return ['js' => ['assets/js/site/form.js']];
    }

    public function translatable(): array
    {
        return ['submit_label' => 'text'];
    }
}
