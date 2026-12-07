<?php
defined('KALYX_ENTRY') || exit;
/** @var callable $e @var string $status */
$labels = ['draft' => ['borrador', 'pill-info'], 'review' => ['en revisión', 'pill-warn'], 'published' => ['publicada', 'pill-ok']];
[$text, $class] = $labels[$status] ?? [$status, 'pill-info'];
?><span class="pill <?= $e($class) ?>"><?= $e($text) ?></span>
