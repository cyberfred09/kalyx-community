<?php
defined('KALYX_ENTRY') || exit;
/**
 * @var callable $e
 * @var string $content HTML ya renderizado
 * @var string $nonce
 * @var int $step
 * @var string $title
 * @var string $version
 * @var callable $t traduce un texto (ADR-0042)
 * @var string $lang idioma del Wizard
 */
$steps = [1 => $t('Requisitos'), 2 => $t('Base de datos'), 3 => $t('Administrador'), 4 => $t('Listo')];
?>
<!DOCTYPE html>
<html lang="<?= $e($lang) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $e($title) ?> · <?= $e($t('Instalación de KALYX CMS')) ?></title>
<style nonce="<?= $e($nonce) ?>">
:root{
  /* Mismos tokens que el panel (ADR-0041). Sin sesión todavía: sigue el tema del sistema. */
  color-scheme:light dark;
  --bg:#f0f2f5;--card:#ffffff;--field:#ffffff;--line:#dcdfe4;--line-2:#c3c8d0;--text:#1d2733;--muted:#5d6b7c;
  --accent:#2f6fed;--accent-ink:#ffffff;--accent-soft:#e8f0fe;--accent-line:#b9cffb;
  --ok:#1a7f45;--ok-soft:#e3f4ea;--ok-line:#a9d9bb;--warn:#8a5a00;--warn-soft:#fff4d6;--warn-line:#f0d48a;--fail:#c62828;--fail-soft:#fdecea;--fail-line:#f3b4ae;
  --radius:6px;--font:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;--mono:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
}
@media (prefers-color-scheme:dark){:root{
  --bg:#0f151c;--card:#18212b;--field:#0f151c;--line:#2a3745;--line-2:#3a4a5c;--text:#e6ebf1;--muted:#9aa9ba;
  --accent:#5b93ff;--accent-ink:#0b1220;--accent-soft:#1c2b47;--accent-line:#2c4573;
  --ok:#4ade80;--ok-soft:#12301f;--ok-line:#1f5133;--warn:#fbbf24;--warn-soft:#3a2c0a;--warn-line:#6b4e0e;--fail:#f87171;--fail-soft:#3b1616;--fail-line:#7a2626;
}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--text);font:15px/1.55 var(--font);padding:2rem 1rem 3rem}
.wizard{max-width:46rem;margin:0 auto}
.brand{font-weight:800;letter-spacing:.18em;font-size:1.3rem;color:var(--text)}
.brand span{color:var(--accent);font-weight:600;letter-spacing:.08em;margin-left:.4rem;font-size:.8rem;vertical-align:middle}
.steps{display:flex;gap:.5rem;list-style:none;padding:0;margin:1.25rem 0 1.5rem;flex-wrap:wrap}
.steps li{flex:1 1 8rem;display:flex;align-items:center;gap:.5rem;color:var(--muted);font-size:.85rem;padding:.5rem .65rem;border:1px solid var(--line);border-radius:var(--radius)}
.steps .n{display:inline-grid;place-items:center;width:1.5rem;height:1.5rem;border-radius:50%;background:var(--line);font-size:.75rem;font-weight:700;flex:none}
.steps .done{color:var(--text)}.steps .done .n{background:var(--ok);color:var(--card)}
.steps .current{color:var(--text);border-color:var(--accent)}.steps .current .n{background:var(--accent);color:var(--accent-ink)}
.card{background:var(--card);border:1px solid var(--line);border-radius:var(--radius);padding:1.75rem}
h1{font-size:1.35rem;margin:0 0 .35rem}h2{font-size:.8rem;text-transform:uppercase;letter-spacing:.08em;color:var(--muted);margin:1.75rem 0 .6rem}
p{margin:.4rem 0 1rem}.muted{color:var(--muted)}
table{width:100%;border-collapse:collapse;font-size:.9rem}
td{padding:.45rem .25rem;border-bottom:1px solid var(--line);vertical-align:top}
td:first-child{font-family:var(--mono);font-size:.82rem;white-space:nowrap;padding-right:1rem}
.badge{display:inline-block;min-width:3.4rem;text-align:center;font-size:.72rem;font-weight:700;padding:.15rem .45rem;border-radius:5px;margin-right:.5rem}
.b-ok{background:var(--ok-soft);color:var(--ok)}.b-warn{background:var(--warn-soft);color:var(--warn)}.b-fail{background:var(--fail-soft);color:var(--fail)}
.alert{border-radius:var(--radius);padding:.8rem 1rem;margin:0 0 1.25rem;border:1px solid}
.alert ul{margin:.25rem 0 0;padding-left:1.1rem}
.alert-fail{background:var(--fail-soft);border-color:var(--fail-line);color:var(--text)}
.alert-warn{background:var(--warn-soft);border-color:var(--warn-line);color:var(--text)}
.alert-info{background:var(--accent-soft);border-color:var(--accent-line);color:var(--text)}
.alert-ok{background:var(--ok-soft);border-color:var(--ok-line);color:var(--text)}
form{margin:0}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:1rem}
.grid .full{grid-column:1/-1}
@media (max-width:560px){.grid{grid-template-columns:1fr}}
label{display:block;font-size:.85rem;font-weight:600;margin-bottom:.3rem}
label small{font-weight:400;color:var(--muted)}
input,select{width:100%;background:var(--field);color:var(--text);border:1px solid var(--line-2);border-radius:8px;padding:.6rem .7rem;font:inherit}
input:focus,select:focus{outline:2px solid var(--accent);outline-offset:1px;border-color:transparent}
input[readonly]{color:var(--muted)}
.key{font-family:var(--mono);letter-spacing:.08em}
code,.path{font-family:var(--mono);font-size:.82rem;background:var(--bg);border:1px solid var(--line);border-radius:6px;padding:.1rem .35rem;word-break:break-all}
pre{background:var(--bg);border:1px solid var(--line);border-radius:8px;padding:.75rem;overflow-x:auto;font:.82rem/1.5 var(--mono)}
.actions{display:flex;justify-content:space-between;align-items:center;gap:1rem;margin-top:1.5rem;flex-wrap:wrap}
.btn{display:inline-block;background:var(--accent);color:var(--accent-ink);font-weight:700;border:0;border-radius:8px;padding:.7rem 1.3rem;font:inherit;font-weight:700;cursor:pointer;text-decoration:none}
.btn:disabled{opacity:.55;cursor:wait}
.engines{border:0;padding:0;margin:0 0 1rem;display:grid;gap:.5rem}.engines legend{font-weight:600;margin-bottom:.4rem}
.engine{display:flex;gap:.6rem;align-items:flex-start;border:1px solid var(--line-2);border-radius:8px;padding:.6rem .8rem;cursor:pointer}
.engine input{width:auto;margin-top:.25rem}.engine small{display:block;opacity:.75;font-weight:400}
.langs{display:flex;gap:.8rem;justify-content:flex-end;font-size:.85rem;margin:-.4rem 0 .6rem}.langs [aria-current]{font-weight:700}
.btn-ghost{background:transparent;color:var(--accent);border:1px solid var(--accent)}
.link{color:var(--accent)}
footer{color:var(--muted);font-size:.78rem;text-align:center;margin-top:1.5rem}
</style>
</head>
<body>
<main class="wizard">
  <header>
    <div class="brand">KALYX<span>CMS · <?= $e($t('Instalación')) ?></span></div>
    <ol class="steps" aria-label="<?= $e($t('Progreso de la instalación')) ?>">
      <?php foreach ($steps as $n => $label): ?>
        <li class="<?= $n < $step ? 'done' : ($n === $step ? 'current' : '') ?>"<?= $n === $step ? ' aria-current="step"' : '' ?>>
          <span class="n"><?= $n < $step ? '✓' : $n ?></span><?= $e($label) ?>
        </li>
      <?php endforeach; ?>
    </ol>
  </header>
  <section class="card">
    <?= $content ?>
  </section>
  <footer>KALYX CMS <?= $e($version) ?></footer>
</main>
<script nonce="<?= $e($nonce) ?>">
document.querySelectorAll('form[data-busy]').forEach(function (form) {
  form.addEventListener('submit', function () {
    var button = form.querySelector('button[type=submit]');
    if (button) { button.disabled = true; button.textContent = form.getAttribute('data-busy'); }
  });
});
</script>
</body>
</html>
