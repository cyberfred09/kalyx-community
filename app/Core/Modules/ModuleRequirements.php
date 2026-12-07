<?php
declare(strict_types=1);

namespace Kalyx\Core\Modules;

defined('KALYX_ENTRY') || exit;

/**
 * Dependencias y requisitos de los módulos opcionales (v2, comercio C1–C2).
 *
 * Un manifiesto puede declarar:
 *   'requires' => ['catalog']                  módulos que tienen que estar activos a la vez;
 *   'checks'   => ['site.commerce_data', …]    comprobaciones del sitio que tienen que cumplirse
 *                                              para ACTIVARLO (no se vuelven a exigir después).
 *
 * Las comprobaciones las registra el núcleo con check(): cada una devuelve la lista de lo que falta
 * (vacía = cumple), en frases para mostrar a la persona.
 */
final class ModuleRequirements
{
    /** @var array<string, \Closure(): list<string>> */
    private array $checks = [];

    public function __construct(private readonly ModuleRegistry $modules)
    {
    }

    /** @param \Closure(): list<string> $check */
    public function check(string $key, \Closure $check): void
    {
        $this->checks[$key] = $check;
    }

    /**
     * Lo que impide activar $name ahora: módulos necesarios que no están en $selection y
     * comprobaciones del sitio que fallan.
     *
     * @param list<string> $selection módulos opcionales que quedarían activos
     * @return list<string>
     */
    public function missing(string $name, array $selection, bool $withChecks = true): array
    {
        $m = $this->modules->manifest($name);
        if ($m === null) {
            return [];
        }
        $missing = [];
        foreach ($this->modules->requires($name) as $dep) {
            if ($this->modules->isOptional($dep) && !in_array($dep, $selection, true)) {
                $label = $this->modules->manifest($dep)['label'] ?? $dep;
                $missing[] = t('activar el módulo «{modulo}»', ['modulo' => t((string) $label)]);
            }
        }
        if ($withChecks) {
            foreach ((array) ($m['checks'] ?? []) as $key) {
                $check = $this->checks[(string) $key] ?? null;
                // Una comprobación desconocida no se da por buena: el módulo no se activa.
                foreach ($check !== null ? $check() : [t('una comprobación desconocida ({clave})', ['clave' => (string) $key])] as $gap) {
                    $missing[] = (string) $gap;
                }
            }
        }
        return $missing;
    }

    /**
     * Valida un cambio de módulos. Los que se activan ahora necesitan sus módulos y sus
     * comprobaciones; los que ya estaban activos, solo sus módulos (así desactivar «Catálogo» con la
     * tienda activa se rechaza, pero un SMTP caído no impide tocar otros módulos).
     *
     * @param list<string> $old
     * @param list<string> $new
     * @return array<string, list<string>> etiqueta del módulo => lo que falta
     */
    public function validate(array $old, array $new): array
    {
        $errors = [];
        foreach ($new as $name) {
            $missing = $this->missing($name, $new, !in_array($name, $old, true));
            if ($missing !== []) {
                $errors[t((string) ($this->modules->manifest($name)['label'] ?? $name))] = $missing;
            }
        }
        return $errors;
    }

    /**
     * Estado de cada módulo opcional para la pantalla de Ajustes: lo que falta para activarlo (si
     * no lo está) y de qué módulos depende.
     *
     * @return array<string, array{missing: list<string>, requires: list<string>}>
     */
    public function overview(): array
    {
        $active = array_map(static fn (array $m): string => (string) $m['name'], $this->modules->active());
        $out = [];
        foreach ($this->modules->all() as $m) {
            if (!($m['optional'] ?? false)) {
                continue;
            }
            $name = (string) $m['name'];
            $labels = array_map(fn (string $d): string => t((string) ($this->modules->manifest($d)['label'] ?? $d)), $this->modules->requires($name));
            $out[$name] = [
                'missing' => in_array($name, $active, true) ? [] : $this->missing($name, array_values(array_unique([...$active, $name]))),
                'requires' => $labels,
            ];
        }
        return $out;
    }
}
