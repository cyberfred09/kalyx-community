<?php
defined('KALYX_ENTRY') || exit;
/**
 * Ajustes → Asistentes de IA (v3, V3-c): nivel 1 (atención al visitante), prueba y retención.
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var array<string, mixed> $config AgentLevels::get(1)
 * @var list<string> $blockers
 * @var list<array<string, mixed>> $collections públicas
 * @var array{name: string, provider: string}|null $connection
 * @var array{hourly_limit: int|null, daily_limit: int|null} $limits
 * @var string $useLabel
 * @var int $retention
 * @var array<string, array{0: string, 1: string}> $toolLabels
 * @var bool $mailReady
 * @var bool $agendaReady
 * @var string $nonce
 * @var array<string, mixed> $config2 AgentLevels::get(2) (V3-e2)
 * @var list<string> $blockers2
 * @var array{name: string, provider: string}|null $connection2
 * @var array{hourly_limit: int|null, daily_limit: int|null} $limits2
 * @var string $useLabel2
 * @var bool $developer el usuario es el propietario del agente de desarrollo (V3-f1)
 */
use Kalyx\Domain\Agent\AgentLevels;

$c = $config;
?>
<p class="muted"><?= $e(t('El asistente responde a los visitantes solo con lo que hay en la base de conocimiento y cita los enlaces. Si no lo sabe, lo dice y da el contacto del departamento.')) ?></p>
<p><a href="#nivel1"><?= $e(t('Configuración')) ?></a> · <?php if (\Kalyx\Core\Edition::has('commerce')): ?><a href="#nivel2"><?= $e(t('Nivel 2 · Clientes')) ?></a> · <?php endif; ?><a href="#probar"><?= $e(t('Probar como visitante')) ?></a> · <a href="#conversaciones"><?= $e(t('Conversaciones')) ?></a> · <a href="<?= $e($url('/admin/assistants/knowledge')) ?>"><?= $e(t('Base de conocimiento')) ?></a><?php if ($developer ?? false): ?> · <a href="<?= $e($url('/admin/developer')) ?>"><?= $e(t('Nivel 3 · Agente de desarrollo')) ?></a><?php endif; ?></p>

<section class="panel narrow" id="nivel1">
  <h2><?= $e(t('Nivel 1 · Atención al visitante')) ?>
    <?php if ($c['is_active'] && $blockers === []): ?><span class="pill pill-ok"><?= $e(t('Activo')) ?></span><?php else: ?><span class="pill pill-muted"><?= $e(t('Inactivo')) ?></span><?php endif; ?></h2>
  <p class="small"><?= $connection !== null
      ? $e(t('Conexión: «{conexion}». Tope diario: {tope}.', ['conexion' => $connection['name'], 'tope' => $limits['daily_limit'] !== null ? (string) $limits['daily_limit'] : t('sin tope')]))
      : $e(t('Sin conexión de IA.')) ?> <a href="<?= $e($url('/admin/ai')) ?>"><?= $e(t('Cambiar en Inteligencia artificial')) ?></a></p>
  <?php foreach ($blockers as $b): ?><p class="pill pill-warn"><?= $e($b) ?></p><?php endforeach; ?>

  <form method="post" action="<?= $e($url('/admin/assistants/levels/1')) ?>"><?= $csrfField ?>
    <label class="check"><input type="checkbox" name="is_active" value="1"<?= $c['is_active'] ? ' checked' : '' ?>> <?= $e(t('Activar el asistente en el sitio')) ?></label>
    <p class="hint"><?= $e(t('Además, coloca el widget «Asistente» en el pie del sitio (Diseño) o en las páginas donde quieras que aparezca.')) ?></p>

    <fieldset class="fieldset"><legend><?= $e(t('Colecciones con las que responde')) ?></legend>
      <?php if ($collections === []): ?><p class="muted small"><?= $e(t('Aún no hay colecciones públicas.')) ?> <a href="<?= $e($url('/admin/assistants/knowledge')) ?>"><?= $e(t('Crear una')) ?></a></p><?php endif; ?>
      <?php foreach ($collections as $col): ?>
        <label class="check"><input type="checkbox" name="collections[]" value="<?= (int) $col['id'] ?>"<?= in_array((int) $col['id'], $c['collections'], true) ? ' checked' : '' ?>>
          <?= $e($col['name']) ?> <span class="muted small">· <?= $e(t('{n, plural, one {1 documento} other {{n} documentos}}', ['n' => (int) $col['documents']])) ?></span></label>
      <?php endforeach; ?>
      <p class="hint"><?= $e(t('Las colecciones internas no se ofrecen: son solo para el asistente del panel.')) ?></p>
    </fieldset>

    <fieldset class="fieldset"><legend><?= $e(t('Herramientas')) ?></legend>
      <?php foreach (AgentLevels::tools(1) as $tool): ?>
        <label class="check"><input type="checkbox" name="tools[]" value="<?= $e($tool) ?>"<?= in_array($tool, $c['tools'], true) ? ' checked' : '' ?>> <?= $e($toolLabels[$tool][0]) ?></label>
        <p class="hint"><?= $e($toolLabels[$tool][1]) ?>
          <?php if ($tool === 'notify_email' && !$mailReady): ?><span class="pill pill-warn"><?= $e(t('El correo del sitio no está configurado (Ajustes → Correo).')) ?></span><?php endif; ?>
          <?php if ($tool === 'agenda' && !$agendaReady): ?><a href="<?= $e($url('/admin/agenda')) ?>"><?= $e(t('Configura antes el horario de la agenda')) ?></a><?php endif; ?></p>
      <?php endforeach; ?>
      <p class="hint"><?= $e(t('Las acciones nunca se hacen solas: el visitante ve un resumen y pulsa «Enviar» o «Reservar». El destino es siempre el que configuras aquí.')) ?></p>
    </fieldset>

    <div class="field"><label for="ag-name"><?= $e(t('Nombre del asistente')) ?></label>
      <input id="ag-name" name="name" maxlength="60" value="<?= $e($c['name']) ?>" placeholder="<?= $e(t('Asistente')) ?>"></div>
    <div class="field"><label for="ag-welcome"><?= $e(t('Mensaje de bienvenida')) ?></label>
      <textarea id="ag-welcome" name="welcome" rows="2" maxlength="500" placeholder="<?= $e(t('¡Hola! ¿En qué te puedo ayudar?')) ?>"><?= $e($c['welcome']) ?></textarea></div>
    <div class="field"><label for="ag-instr"><?= $e(t('Instrucciones y tono')) ?></label>
      <textarea id="ag-instr" name="instructions" rows="5" maxlength="<?= AgentLevels::INSTRUCTIONS_MAX ?>" aria-describedby="ag-instr-hint" placeholder="<?= $e(t('No describas lo que vas a hacer ni lo que estás buscando o pensando. Responde solo con la respuesta final para el visitante.')) ?>"><?= $e($c['instructions']) ?></textarea>
      <p class="hint" id="ag-instr-hint"><?= $e(t('Recomendado: empieza con «No describas lo que vas a hacer ni lo que estás buscando o pensando. Responde solo con la respuesta final para el visitante.» y añade después lo tuyo, por ejemplo: «Tutea, sé breve y recomienda la garantía ampliada cuando hablen de averías». No pueden saltarse las reglas fijas: responder solo con la base de conocimiento, no inventar y no pedir datos sensibles.')) ?></p></div>

    <fieldset class="fieldset"><legend><?= $e(t('Contacto del departamento')) ?></legend>
      <p class="hint"><?= $e(t('Lo que dará el asistente cuando no sepa la respuesta. Si lo dejas vacío, el correo y el teléfono del sitio (si los publicas).')) ?></p>
      <div class="form-grid">
        <div class="field"><label for="ag-email"><?= $e(t('Correo')) ?></label><input id="ag-email" name="contact_email" type="email" maxlength="190" value="<?= $e($c['contact']['email']) ?>"></div>
        <div class="field"><label for="ag-phone"><?= $e(t('Teléfono')) ?></label><input id="ag-phone" name="contact_phone" maxlength="40" value="<?= $e($c['contact']['phone']) ?>"></div>
      </div>
      <div class="field"><label for="ag-hours"><?= $e(t('Horario')) ?></label><input id="ag-hours" name="contact_hours" maxlength="200" value="<?= $e($c['contact']['hours']) ?>" placeholder="<?= $e(t('De lunes a viernes, de 9:00 a 18:00')) ?>"></div>
      <div class="field"><label for="ag-note"><?= $e(t('Nota')) ?></label><input id="ag-note" name="contact_note" maxlength="500" value="<?= $e($c['contact']['note']) ?>"></div>
    </fieldset>

    <fieldset class="fieldset" id="avisos"><legend><?= $e(t('Avisos al departamento')) ?></legend>
      <div class="field"><label for="ag-nemail"><?= $e(t('Correo que recibe los avisos')) ?></label>
        <input id="ag-nemail" name="notify_email" type="email" maxlength="190" value="<?= $e($c['notify']['email']) ?>"></div>
      <div class="form-grid">
        <div class="field"><label for="ag-tgtoken"><?= $e(t('Token del bot de Telegram')) ?></label>
          <input id="ag-tgtoken" name="telegram_token" type="password" autocomplete="off" maxlength="100"
            placeholder="<?= $e($c['notify']['telegram_token'] !== '' ? t('Guardado: déjalo vacío para mantenerlo') : '123456789:AA…') ?>"></div>
        <div class="field"><label for="ag-tgchat"><?= $e(t('Chat de Telegram del departamento')) ?></label>
          <input id="ag-tgchat" name="telegram_chat" maxlength="40" value="<?= $e($c['notify']['telegram_chat']) ?>" placeholder="-1001234567890"></div>
      </div>
      <?php if ($c['notify']['telegram_token'] !== ''): ?>
        <label class="check"><input type="checkbox" name="telegram_clear" value="1"> <?= $e(t('Borrar el token guardado')) ?></label>
      <?php endif; ?>
      <p class="hint"><?= $e(t('Crea el bot con @BotFather, añádelo al grupo del departamento y escribe aquí el identificador del grupo. El token se guarda cifrado y no se vuelve a mostrar.')) ?></p>
    </fieldset>

    <fieldset class="fieldset"><legend><?= $e(t('Límites')) ?></legend>
      <div class="form-grid">
        <?php foreach (AgentLevels::LIMITS as $key => [$min, $max]): ?>
          <div class="field"><label for="ag-<?= $e($key) ?>"><?= $e(t(AgentLevels::LIMIT_LABELS[$key])) ?></label>
            <input id="ag-<?= $e($key) ?>" name="<?= $e($key) ?>" type="number" min="<?= $min ?>" max="<?= $max ?>" value="<?= (int) $c[$key] ?>" required></div>
        <?php endforeach; ?>
      </div>
      <p class="hint"><?= $e(t('El tope diario de peticiones al modelo se pone en el uso «{uso}» de Inteligencia artificial; es obligatorio para activar el asistente.', ['uso' => $useLabel])) ?></p>
    </fieldset>
    <button class="btn" type="submit"><?= $e(t('Guardar')) ?></button>
  </form>
  <?php if ($c['notify']['email'] !== '' || $c['notify']['telegram_token'] !== ''): ?>
    <p>
      <?php foreach (['email' => t('Enviar prueba por correo'), 'telegram' => t('Enviar prueba por Telegram')] as $ch => $label): ?>
        <?php if (($ch === 'email' && $c['notify']['email'] !== '') || ($ch === 'telegram' && $c['notify']['telegram_token'] !== '' && $c['notify']['telegram_chat'] !== '')): ?>
          <form method="post" action="<?= $e($url('/admin/assistants/levels/1/notify-test')) ?>" class="inline"><?= $csrfField ?>
            <input type="hidden" name="channel" value="<?= $e($ch) ?>"><button class="btn btn-ghost btn-sm" type="submit"><?= $e($label) ?></button></form>
        <?php endif; ?>
      <?php endforeach; ?>
    </p>
  <?php endif; ?>
</section>

<?php if (\Kalyx\Core\Edition::has('commerce')): /* nivel 2: «Mi cuenta», no en Community (ADR-0059) */ ?>
<section class="panel narrow" id="nivel2">
  <?php $c2 = $config2; ?>
  <h2><?= $e(t('Nivel 2 · Clientes con sesión')) ?>
    <?php if ($c2['is_active'] && $blockers2 === []): ?><span class="pill pill-ok"><?= $e(t('Activo')) ?></span><?php else: ?><span class="pill pill-muted"><?= $e(t('Inactivo')) ?></span><?php endif; ?></h2>
  <p class="muted small"><?= $e(t('En «Mi cuenta → Asistente». Además de lo del nivel 1, consulta los pedidos, envíos, descargas, membresías y datos del cliente que ha entrado (solo los suyos: lo decide el servidor, no la IA) y le ofrece abrir un ticket. Esos datos se envían al proveedor de IA para responder: añade un apartado a la política de privacidad (hay un texto en docs/asistente.md).')) ?></p>
  <p class="small"><?= $connection2 !== null
      ? $e(t('Conexión: «{conexion}». Tope diario: {tope}.', ['conexion' => $connection2['name'], 'tope' => $limits2['daily_limit'] !== null ? (string) $limits2['daily_limit'] : t('sin tope')]))
      : $e(t('Sin conexión de IA.')) ?> <a href="<?= $e($url('/admin/ai')) ?>"><?= $e(t('Cambiar en Inteligencia artificial')) ?></a></p>
  <?php foreach ($blockers2 as $b): ?><p class="pill pill-warn"><?= $e($b) ?></p><?php endforeach; ?>

  <form method="post" action="<?= $e($url('/admin/assistants/levels/2')) ?>"><?= $csrfField ?>
    <label class="check"><input type="checkbox" name="is_active" value="1"<?= $c2['is_active'] ? ' checked' : '' ?>> <?= $e(t('Activar el asistente en «Mi cuenta»')) ?></label>

    <fieldset class="fieldset"><legend><?= $e(t('Colecciones con las que responde')) ?></legend>
      <?php foreach ($collections as $col): ?>
        <label class="check"><input type="checkbox" name="collections[]" value="<?= (int) $col['id'] ?>"<?= in_array((int) $col['id'], $c2['collections'], true) ? ' checked' : '' ?>> <?= $e($col['name']) ?></label>
      <?php endforeach; ?>
    </fieldset>

    <fieldset class="fieldset"><legend><?= $e(t('Herramientas')) ?></legend>
      <?php foreach (AgentLevels::tools(2) as $tool): ?>
        <label class="check"><input type="checkbox" name="tools[]" value="<?= $e($tool) ?>"<?= in_array($tool, $c2['tools'], true) ? ' checked' : '' ?>> <?= $e($toolLabels[$tool][0]) ?></label>
        <p class="hint"><?= $e($toolLabels[$tool][1]) ?></p>
      <?php endforeach; ?>
      <p class="hint"><?= $e(t('Las que necesitan un módulo apagado no se ofrecen aunque estén marcadas. El ticket nunca se abre solo: el cliente ve un resumen y pulsa «Abrir ticket».')) ?></p>
    </fieldset>

    <div class="field"><label for="ag2-name"><?= $e(t('Nombre del asistente')) ?></label>
      <input id="ag2-name" name="name" maxlength="60" value="<?= $e($c2['name']) ?>" placeholder="<?= $e(t('Asistente')) ?>"></div>
    <div class="field"><label for="ag2-welcome"><?= $e(t('Mensaje de bienvenida')) ?></label>
      <textarea id="ag2-welcome" name="welcome" rows="2" maxlength="500"><?= $e($c2['welcome']) ?></textarea></div>
    <div class="field"><label for="ag2-instr"><?= $e(t('Instrucciones y tono')) ?></label>
      <textarea id="ag2-instr" name="instructions" rows="4" maxlength="<?= AgentLevels::INSTRUCTIONS_MAX ?>"><?= $e($c2['instructions']) ?></textarea></div>

    <fieldset class="fieldset"><legend><?= $e(t('Contacto del departamento')) ?></legend>
      <div class="form-grid">
        <div class="field"><label for="ag2-email"><?= $e(t('Correo')) ?></label><input id="ag2-email" name="contact_email" type="email" maxlength="190" value="<?= $e($c2['contact']['email']) ?>"></div>
        <div class="field"><label for="ag2-phone"><?= $e(t('Teléfono')) ?></label><input id="ag2-phone" name="contact_phone" maxlength="40" value="<?= $e($c2['contact']['phone']) ?>"></div>
      </div>
      <div class="field"><label for="ag2-hours"><?= $e(t('Horario')) ?></label><input id="ag2-hours" name="contact_hours" maxlength="200" value="<?= $e($c2['contact']['hours']) ?>"></div>
      <div class="field"><label for="ag2-note"><?= $e(t('Nota')) ?></label><input id="ag2-note" name="contact_note" maxlength="500" value="<?= $e($c2['contact']['note']) ?>"></div>
    </fieldset>

    <fieldset class="fieldset"><legend><?= $e(t('Límites')) ?></legend>
      <?php $labels2 = ['per_ip_hour' => t('Mensajes por hora de cada cliente'), 'actions_per_conversation' => t('Tickets por conversación'),
          'actions_per_ip_day' => t('Tickets por día desde una misma conexión (IP)'), 'actions_per_day' => t('Tickets por día en todo el sitio')]; ?>
      <div class="form-grid">
        <?php foreach (AgentLevels::LIMITS as $key => [$min, $max]): ?>
          <div class="field"><label for="ag2-<?= $e($key) ?>"><?= $e($labels2[$key] ?? t(AgentLevels::LIMIT_LABELS[$key])) ?></label>
            <input id="ag2-<?= $e($key) ?>" name="<?= $e($key) ?>" type="number" min="<?= $min ?>" max="<?= $max ?>" value="<?= (int) $c2[$key] ?>" required></div>
        <?php endforeach; ?>
      </div>
      <p class="hint"><?= $e(t('El tope diario de peticiones al modelo se pone en el uso «{uso}» de Inteligencia artificial; es obligatorio para activar el asistente.', ['uso' => $useLabel2])) ?></p>
    </fieldset>
    <button class="btn" type="submit"><?= $e(t('Guardar')) ?></button>
  </form>
  <p><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/assistants/conversations?level=2')) ?>"><?= $e(t('Ver conversaciones del nivel 2')) ?> →</a></p>
</section>
<?php endif; ?>

<section class="panel narrow" id="probar">
  <h2><?= $e(t('Probar como visitante')) ?></h2>
  <p class="muted small"><?= $e(t('Con la configuración guardada, aunque el asistente no esté activo. La prueba no se guarda en las conversaciones, pero sí cuenta en el consumo del uso.')) ?></p>
  <div class="agent-test" data-agent-test data-endpoint="<?= $e($url('/admin/assistants/levels/1/test')) ?>">
    <div class="agent-test-log" data-log aria-live="polite"></div>
    <form data-form class="agent-test-form">
      <label for="ag-test-msg" class="sr-only"><?= $e(t('Mensaje')) ?></label>
      <textarea id="ag-test-msg" rows="2" maxlength="<?= (int) $c['message_max'] ?>" required placeholder="<?= $e(t('Escribe una pregunta como lo haría un visitante')) ?>"></textarea>
      <button class="btn btn-sm" type="submit" data-busy="<?= $e(t('Pensando…')) ?>"><?= $e(t('Enviar')) ?></button>
      <button class="btn btn-ghost btn-sm" type="button" data-reset><?= $e(t('Empezar de nuevo')) ?></button>
    </form>
  </div>
</section>

<section class="panel narrow" id="conversaciones">
  <h2><?= $e(t('Conversaciones')) ?></h2>
  <p class="muted small"><?= $e(t('Se guardan las conversaciones del sitio (sin cookies; de la persona, solo la IP abreviada) y se borran solas pasados los días indicados. Las leen quienes tienen el permiso de conversaciones.')) ?></p>
  <p><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/assistants/conversations')) ?>"><?= $e(t('Ver conversaciones')) ?> →</a></p>
  <form method="post" action="<?= $e($url('/admin/assistants/retention')) ?>" class="form-grid"><?= $csrfField ?>
    <div class="field"><label for="ag-ret"><?= $e(t('Borrar las conversaciones tras (días)')) ?></label>
      <input id="ag-ret" name="days" type="number" min="1" max="365" value="<?= (int) $retention ?>" required></div>
    <div class="field"><button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Guardar')) ?></button></div>
  </form>
</section>
<script type="application/json" id="k-i18n"><?= \Kalyx\Core\Security\Escaper::js(\Kalyx\Core\I18n\Translator::current()->scriptCatalog(['public/assets/js/agent-test.js'])) ?></script>
<script src="<?= $e($url('/assets/js/site/assistant.js')) ?>" nonce="<?= $e($nonce) ?>" defer></script>
<script type="module" src="<?= $e($url('/assets/js/agent-test.js')) ?>" nonce="<?= $e($nonce) ?>"></script>
