<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

defined('KALYX_ENTRY') || exit;

/**
 * Widgets disponibles. Los módulos podrán registrar los suyos (v2) con register().
 */
final class WidgetRegistry
{
    /** @var array<string, WidgetInterface> */
    private array $widgets = [];

    public static function withDefaults(): self
    {
        $registry = new self();
        foreach ([new HeadingWidget(), new TextWidget(), new ButtonWidget(), new SpacerWidget(), new DividerWidget(), new ImageWidget(), new GalleryWidget(), new BannerWidget(), new VideoWidget(), new EmbedWidget(), new MapWidget(), new ClockWidget(), new TableWidget(),
            // V4-c1
            new IconWidget(), new CardsWidget(), new CounterWidget(), new AccordionWidget(), new FaqWidget(), new CallToActionWidget(),
            // V4-c2
            new TestimonialsWidget(), new PricingWidget(), new LogosWidget(), new TimelineWidget()] as $widget) {
            $registry->register($widget);
        }
        return $registry;
    }

    public function register(WidgetInterface $widget): void
    {
        if (!preg_match('/^[a-z][a-z0-9_]{1,31}$/', $widget->name())) {
            throw new \InvalidArgumentException("Nombre de widget inválido: {$widget->name()}");
        }
        if (isset($this->widgets[$widget->name()])) {
            throw new \LogicException("Widget duplicado: {$widget->name()}");
        }
        $this->widgets[$widget->name()] = $widget;
    }

    public function get(string $name): ?WidgetInterface
    {
        return $this->widgets[$name] ?? null;
    }

    /**
     * Catálogo para el editor: nombre, etiqueta y esquema de props. La animación al aparecer
     * (grupo «motion», V4-c1) vale para todos los widgets.
     *
     * @return list<array{name: string, label: string, props_schema: array<string, array<string, mixed>>}>
     */
    public function catalog(): array
    {
        return array_values(array_map(
            static fn (WidgetInterface $w): array => ['name' => $w->name(), 'label' => $w->label(), 'props_schema' => $w->schema(),
                'style_groups' => [...$w->styleGroups(), 'motion'], 'translatable' => $w instanceof TranslatableWidget && $w->translatable() !== []],
            $this->widgets
        ));
    }
}
