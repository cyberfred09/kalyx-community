<?php
declare(strict_types=1);

namespace Modules\Forms\Domain;

defined('KALYX_ENTRY') || exit;

/** Campos estándar y plantillas de formulario para empezar (F3). Las claves se generan nuevas. */
final class FormTemplates
{
    /** Campos estándar: etiqueta en el constructor => definición sin clave. */
    public const STANDARD = [
        'name' => ['type' => 'text', 'label' => /* @t */ 'Nombre', 'required' => true, 'max' => 80],
        'surname' => ['type' => 'text', 'label' => /* @t */ 'Apellidos', 'required' => false, 'max' => 120],
        'email' => ['type' => 'email', 'label' => /* @t */ 'Correo electrónico', 'required' => true],
        'phone' => ['type' => 'phone', 'label' => /* @t */ 'Teléfono', 'required' => false],
        'company' => ['type' => 'text', 'label' => /* @t */ 'Empresa', 'required' => false, 'max' => 120],
        'subject' => ['type' => 'text', 'label' => /* @t */ 'Asunto', 'required' => false, 'max' => 150],
        'message' => ['type' => 'textarea', 'label' => /* @t */ 'Mensaje', 'required' => true, 'max' => 5000],
        'consent' => ['type' => 'consent', 'label' => /* @t */ 'He leído y acepto la política de privacidad.', 'link' => ''],
    ];

    /** Campos estándar con la etiqueta en el idioma actual. @return array<string, array<string, mixed>> */
    public static function standard(): array
    {
        return array_map(static fn (array $f): array => ['label' => t($f['label'])] + $f, self::STANDARD);
    }

    /** plantilla => [nombre, descripción, campos] */
    public static function all(): array
    {
        $s = self::standard();
        return [
            'blank' => [t('En blanco'), t('Empieza sin campos.'), []],
            'contact' => [t('Contacto'), t('Nombre, correo, teléfono, mensaje y consentimiento.'), [$s['name'], $s['email'], $s['phone'], $s['message'], $s['consent']]],
            'survey' => [t('Encuesta de satisfacción'), t('Valoración, recomendación (NPS) y comentarios.'), [
                ['type' => 'rating', 'label' => t('¿Qué valoración nos das?'), 'required' => true, 'max' => 5],
                ['type' => 'scale', 'label' => t('¿Con qué probabilidad nos recomendarías?'), 'required' => true, 'min' => 0, 'max' => 10, 'min_label' => t('Nada probable'), 'max_label' => t('Muy probable')],
                ['type' => 'radio', 'label' => t('¿Cómo nos conociste?'), 'required' => false, 'options' => [t('Buscador'), t('Redes sociales'), t('Recomendación'), t('Otro')]],
                ['type' => 'textarea', 'label' => t('¿Qué podríamos mejorar?'), 'required' => false, 'max' => 2000],
            ]],
            'suggestions' => [t('Buzón de sugerencias'), t('Tema y sugerencia, con nombre opcional.'), [
                ['type' => 'select', 'label' => t('Tema'), 'required' => true, 'options' => [t('Servicio'), t('Web'), t('Instalaciones'), t('Otro')]],
                ['type' => 'textarea', 'label' => t('Tu sugerencia'), 'required' => true, 'max' => 3000],
                ['type' => 'paragraph', 'label' => t('Los datos siguientes son opcionales.')],
                array_merge($s['name'], ['required' => false]), array_merge($s['email'], ['required' => false]),
            ]],
            'signup' => [t('Inscripción'), t('Datos personales, fecha y preferencias.'), [
                $s['name'], $s['surname'], $s['email'], $s['phone'],
                ['type' => 'date', 'label' => t('Fecha preferida'), 'required' => false],
                ['type' => 'checkboxes', 'label' => t('Intereses'), 'required' => false, 'options' => [t('Opción A'), t('Opción B'), t('Opción C')]],
                $s['consent'],
            ]],
        ];
    }

    /** @param list<array<string, mixed>> $fields @return list<array<string, mixed>> con claves nuevas */
    public static function withKeys(array $fields): array
    {
        return array_map(static fn (array $f): array => ['key' => self::key()] + $f, $fields);
    }

    public static function key(): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $key = 'f_';
        foreach (str_split(random_bytes(8)) as $byte) {
            $key .= $alphabet[ord($byte) % 36];
        }
        return $key;
    }
}
