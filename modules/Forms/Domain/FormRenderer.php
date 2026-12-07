<?php
declare(strict_types=1);

namespace Modules\Forms\Domain;

use Kalyx\Core\Security\Escaper;

defined('KALYX_ENTRY') || exit;

/**
 * HTML accesible de un formulario: etiquetas asociadas, fieldset/legend en los grupos, ayuda
 * y errores enlazados con aria-describedby, y región de estado para form.js. Funciona sin
 * JavaScript (POST normal). En el editor y en la vista previa se pinta desactivado.
 */
final class FormRenderer
{
    /**
     * @param array<string, mixed> $form con fields y settings
     * @param array{action?: string, token?: string, version_id?: int, preview?: bool, submit_label?: string, title?: bool,
     *              values?: array<string, mixed>, errors?: array<string, string>, closed?: string|null, privacy_url?: string|null} $o
     *   privacy_url: política del sitio (ADR-0033); la usa el «Leer» del consentimiento si el campo no tiene enlace propio
     */
    public static function render(array $form, array $o): string
    {
        $e = static fn (mixed $v): string => Escaper::html((string) $v);
        $a = static fn (mixed $v): string => Escaper::attr((string) $v);
        $uid = 'kf' . (int) $form['id'] . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $preview = !empty($o['preview']);
        $title = !empty($o['title']) ? '<h2 class="k-form-title">' . $e($form['name']) . '</h2>' : '';
        if (!empty($o['closed'])) {
            return '<div class="k-form k-form-closed">' . $title . '<p class="k-form-message">' . $e($o['closed']) . '</p></div>';
        }
        $values = $o['values'] ?? [];
        $errors = $o['errors'] ?? [];
        $dis = $preview ? ' disabled' : '';

        $html = '';
        foreach ($form['fields'] as $f) {
            $id = $uid . '-' . $f['key'];
            $name = $a($f['key']);
            if ($f['type'] === 'heading') {
                $html .= '<h3 class="k-form-heading">' . $e($f['label']) . '</h3>';
                continue;
            }
            if ($f['type'] === 'paragraph') {
                $html .= '<p class="k-form-paragraph">' . nl2br($e($f['label']), false) . '</p>';
                continue;
            }
            $req = $f['required'] ? ' required' : '';
            $mark = $f['required'] ? ' <span class="k-form-req" aria-hidden="true">*</span>' : '';
            $describe = [];
            $help = '';
            if (($f['help'] ?? '') !== '') {
                $help = '<p class="k-form-help" id="' . $id . '-help">' . $e($f['help']) . '</p>';
                $describe[] = $id . '-help';
            }
            $error = $errors[$f['key']] ?? '';
            $describe[] = $id . '-err';
            $aria = ' aria-describedby="' . implode(' ', $describe) . '"' . ($error !== '' ? ' aria-invalid="true"' : '');
            $err = '<p class="k-form-error" id="' . $id . '-err"' . ($error === '' ? ' hidden' : '') . '>' . $e($error) . '</p>';
            $value = $values[$f['key']] ?? null;
            $ph = ($f['placeholder'] ?? '') !== '' ? ' placeholder="' . $a($f['placeholder']) . '"' : '';
            $group = in_array($f['type'], ['radio', 'checkboxes', 'yesno', 'rating', 'scale'], true);

            $control = match ($f['type']) {
                'text' => '<input type="text" id="' . $id . '" name="' . $name . '" maxlength="' . (int) $f['max'] . '" value="' . $a($value) . '"' . $ph . $req . $aria . $dis . ' autocomplete="' . self::autocomplete($f['label']) . '">',
                'textarea' => '<textarea id="' . $id . '" name="' . $name . '" rows="5" maxlength="' . (int) $f['max'] . '"' . $ph . $req . $aria . $dis . '>' . $e($value) . '</textarea>',
                'email' => '<input type="email" id="' . $id . '" name="' . $name . '" maxlength="254" value="' . $a($value) . '"' . $ph . $req . $aria . $dis . ' autocomplete="email">',
                'phone' => '<input type="tel" id="' . $id . '" name="' . $name . '" maxlength="25" value="' . $a($value) . '"' . $ph . $req . $aria . $dis . ' autocomplete="tel">',
                'url' => '<input type="url" id="' . $id . '" name="' . $name . '" maxlength="2048" value="' . $a($value) . '"' . $ph . $req . $aria . $dis . ' autocomplete="url">',
                'number' => '<input type="number" id="' . $id . '" name="' . $name . '" step="' . ($f['decimals'] > 0 ? '0.' . str_repeat('0', $f['decimals'] - 1) . '1' : '1') . '"'
                    . ($f['min'] !== null ? ' min="' . $a($f['min']) . '"' : '') . ($f['max'] !== null ? ' max="' . $a($f['max']) . '"' : '')
                    . ' value="' . $a($value) . '"' . $ph . $req . $aria . $dis . ' inputmode="decimal">',
                'date' => '<input type="date" id="' . $id . '" name="' . $name . '" value="' . $a($value) . '"' . $req . $aria . $dis . '>',
                'select' => '<select id="' . $id . '" name="' . $name . '"' . $req . $aria . $dis . '><option value="">' . $e(t('Elige una opción')) . '</option>'
                    . implode('', array_map(static fn (string $opt): string => '<option value="' . $a($opt) . '"' . ($value === $opt ? ' selected' : '') . '>' . $e($opt) . '</option>', $f['options'])) . '</select>',
                'radio' => self::choices('radio', $f, $id, $f['options'], $f['options'], [$value], $req, $dis),
                'checkboxes' => self::choices('checkbox', $f, $id, $f['options'], $f['options'], is_array($value) ? $value : [], '', $dis),
                'yesno' => self::choices('radio', $f, $id, [t('Sí'), t('No')], ['yes', 'no'], [$value === true ? 'yes' : ($value === false ? 'no' : null)], $req, $dis),
                'rating' => self::choices('radio', $f, $id, array_map(static fn (int $n): string => t('{n, plural, one {1 estrella} other {{n} estrellas}}', ['n' => $n]), range(1, $f['max'])),
                    array_map('strval', range(1, $f['max'])), [(string) $value], $req, $dis, 'k-form-rating'),
                'scale' => self::choices('radio', $f, $id, array_map('strval', range($f['min'], $f['max'])), array_map('strval', range($f['min'], $f['max'])), [(string) $value], $req, $dis, 'k-form-scale')
                    . (($f['min_label'] ?? '') !== '' || ($f['max_label'] ?? '') !== '' ? '<span class="k-form-scale-labels"><span>' . $e($f['min_label']) . '</span><span>' . $e($f['max_label']) . '</span></span>' : ''),
                'consent' => '<label class="k-form-check"><input type="checkbox" id="' . $id . '" name="' . $name . '" value="1"' . ($value ? ' checked' : '') . ' required' . $aria . $dis . '> <span>' . $e($f['label'])
                    . (($link = self::consentLink((string) ($f['link'] ?? ''), $o['privacy_url'] ?? null)) !== null ? ' <a href="' . $a(Escaper::safeUrl($link)) . '" target="_blank" rel="noopener">' . $e(t('Leer')) . '</a>' : '') . '</span></label>',
                default => '',
            };
            $classes = 'k-form-field k-form-' . $f['type'] . ($error !== '' ? ' has-error' : '');
            if ($f['type'] === 'consent') {
                $html .= '<div class="' . $classes . '" data-key="' . $name . '">' . $control . $help . $err . '</div>';
            } elseif ($group) {
                $html .= '<fieldset class="' . $classes . '" data-key="' . $name . '"' . $aria . '><legend>' . $e($f['label']) . $mark . '</legend>' . $help . $control . $err . '</fieldset>';
            } else {
                $html .= '<div class="' . $classes . '" data-key="' . $name . '"><label for="' . $id . '">' . $e($f['label']) . $mark . '</label>' . $help . $control . $err . '</div>';
            }
        }

        $label = ($o['submit_label'] ?? '') !== '' ? $o['submit_label'] : ($form['settings']['submit_label'] ?? t('Enviar'));
        $hidden = $preview ? '' : '<input type="hidden" name="_v" value="' . (int) ($o['version_id'] ?? 0) . '"><input type="hidden" name="_t" value="' . $a($o['token'] ?? '') . '">'
            . '<div class="k-form-hp" aria-hidden="true"><label>' . $e(t('No rellenes este campo')) . ' <input type="text" name="' . SubmissionService::HONEYPOT . '" tabindex="-1" autocomplete="off"></label></div>';
        $formError = $errors['_form'] ?? '';
        return '<form class="k-form" method="post" action="' . $a($o['action'] ?? '#') . '"' . ($preview ? '' : ' data-k-form') . ' novalidate>'
            . $title . $hidden . $html
            . '<p class="k-form-note"><span aria-hidden="true">*</span> ' . $e(t('Obligatorio')) . '</p>'
            . '<div class="k-form-status' . ($formError !== '' ? ' is-error' : '') . '" role="status" aria-live="polite">' . $e($formError) . '</div>'
            . '<p><button type="submit" class="k-button k-button-primary"' . $dis . '>' . $e($label) . '</button></p></form>';
    }

    /**
     * @param list<string> $labels
     * @param list<string> $values
     * @param list<mixed> $checked
     */
    private static function choices(string $type, array $f, string $id, array $labels, array $values, array $checked, string $req, string $dis, string $class = ''): string
    {
        $out = '<span class="k-form-choices ' . $class . '">';
        foreach ($values as $i => $v) {
            $out .= '<label class="k-form-check"><input type="' . $type . '" name="' . Escaper::attr($f['key']) . ($type === 'checkbox' ? '[]' : '') . '" value="' . Escaper::attr($v) . '"'
                . (in_array($v, $checked, true) ? ' checked' : '') . ($i === 0 ? $req : '') . $dis . '> <span>' . Escaper::html($labels[$i]) . '</span></label>';
        }
        return $out . '</span>';
    }

    /**
     * Enlace del «Leer»: el propio del campo o, si no tiene (o es el «/privacidad» de las
     * plantillas antiguas), la política publicada del sitio. Sin ninguno, no hay enlace.
     */
    private static function consentLink(string $own, ?string $privacy): ?string
    {
        $own = trim($own);
        if ($own !== '' && $own !== '/privacidad') {
            return $own;
        }
        return $privacy;
    }

    /** Autocompletado razonable según la etiqueta de un texto corto (nombre, apellidos, empresa). */
    private static function autocomplete(string $label): string
    {
        $l = mb_strtolower($label);
        return match (true) {
            str_contains($l, 'apellido') => 'family-name',
            str_contains($l, 'nombre') => 'given-name',
            str_contains($l, 'empresa') => 'organization',
            default => 'off',
        };
    }
}
