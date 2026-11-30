<?php
/** Planilha de inventário (modelo SEDUC) de uma entidade. */

include('../../../inc/includes.php');
require_once __DIR__ . '/../src/compat.php';
require_once __DIR__ . '/../src/InventorySheet.php';

use GlpiPlugin\Mafasa\EntitiesReport;
use GlpiPlugin\Mafasa\InventorySheet;
use GlpiPlugin\Mafasa\Report;
use GlpiPlugin\Mafasa\TrallaReport;

Session::checkLoginUser();

if (!EntitiesReport::canView()) {
    mafasa_display_right_error(__('Você não tem permissão para acessar os relatórios.', 'mafasa'));
    return;
}

function mf_pl_esc($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function mf_pl_post(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $default;
    return is_scalar($value) ? trim((string) $value) : $default;
}

$entities = [];
$error = null;
try {
    foreach (EntitiesReport::getRows() as $entity) {
        $entities[(int) $entity['id']] = $entity;
    }
} catch (Throwable $e) {
    $error = __('Não foi possível consultar as entidades do GLPI.', 'mafasa');
}

$entityId = isset($_POST['entity']) && is_scalar($_POST['entity']) ? (int) $_POST['entity'] : -1;
$visitStatuses = ['Concluída', 'Pendente', 'Cancelada'];

if (isset($_POST['gerar']) && $error === null) {
    mafasa_check_csrf($_POST);
    try {
        // Só entidades visíveis para o usuário entram em $entities.
        if (!isset($entities[$entityId])) {
            throw new RuntimeException('Selecione a entidade.');
        }
        $cie = InventorySheet::cieFor((string) $entities[$entityId]['name']);
        $technicians = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', mf_pl_post('tecnicos')) ?: [])));
        foreach ($technicians as $email) {
            if (!preg_match('/^[^@\s]+@(apoiofde|educacao)\.sp\.gov\.br$/i', $email)) {
                throw new RuntimeException('O modelo só aceita e-mails @apoiofde.sp.gov.br ou @educacao.sp.gov.br: ' . $email);
            }
        }
        $ticket = mf_pl_post('chamado');
        if (mb_strlen($ticket) > 30) {
            throw new RuntimeException('O número do chamado deve ter no máximo 30 caracteres.');
        }
        $visitStatus = mf_pl_post('status_visita');
        foreach (['abertura' => 'a data de abertura do chamado', 'chamado' => 'o número do chamado',
            'visita' => 'a data da visita', 'status_visita' => 'o status da visita'] as $field => $label) {
            if (mf_pl_post($field) === '') {
                throw new RuntimeException('Informe ' . $label . '.');
            }
        }
        if ($technicians === []) {
            throw new RuntimeException('Informe ao menos um técnico responsável.');
        }
        if (!in_array($visitStatus, $visitStatuses, true)) {
            throw new RuntimeException('Status da visita inválido.');
        }
        $common = [
            'cie'           => $cie,
            'ure'           => mb_strtoupper(mf_pl_post('ure', 'JALES')),
            'abertura'      => InventorySheet::excelDate(mf_pl_post('abertura')),
            'chamado'       => $ticket,
            'visita'        => InventorySheet::excelDate(mf_pl_post('visita')),
            'status_visita' => $visitStatus,
        ];
        $sheets = InventorySheet::collect($entityId);
        if (array_sum(array_map('count', $sheets)) === 0) {
            throw new RuntimeException('Nenhum equipamento encontrado nesta entidade (ou seu perfil não pode vê-los).');
        }
        $file = InventorySheet::build($sheets, $common, $technicians);
        $name = InventorySheet::fileName($cie, (string) $entities[$entityId]['name']);
        $ascii = trim((string) preg_replace('/[^A-Za-z0-9 ._-]+/', '', (string) @iconv('UTF-8', 'ASCII//TRANSLIT', $name)));
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('Content-Length: ' . filesize($file));
        header('Cache-Control: private, no-store');
        readfile($file);
        unlink($file);
        exit;
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log('[Mafasa] planilha: ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine());
        $error = __('Não foi possível gerar a planilha.', 'mafasa');
    }
}

Html::header(__('Relatórios', 'mafasa'), $_SERVER['PHP_SELF'], 'tools', Report::class);

$webdir = mafasa_web_dir('mafasa');
echo "<link rel='stylesheet' href='" . mf_pl_esc($webdir . '/public/css/mafasa.css?v=' . PLUGIN_MAFASA_VERSION) . "'>";
echo "<div class='mf-page'>";
echo "<div class='mf-page-header'><h2>" . mf_pl_esc(__('Planilha de Inventário', 'mafasa')) . "</h2></div>";

echo "<div class='mf-actions mf-nav'>";
if (Report::canView()) {
    echo "<a class='mf-btn' href='" . mf_pl_esc($webdir . '/front/report.php') . "'>" . mf_pl_esc(__('Ativos', 'mafasa')) . "</a>";
}
if (class_exists('Ticket') && Ticket::canView()) {
    echo "<a class='mf-btn' href='" . mf_pl_esc($webdir . '/front/tickets.php') . "'>" . mf_pl_esc(__('Chamados', 'mafasa')) . "</a>";
}
if (TrallaReport::isReady()) {
    echo "<a class='mf-btn' href='" . mf_pl_esc($webdir . '/front/boards.php') . "'>" . mf_pl_esc(__('Tralla', 'mafasa')) . "</a>";
}
echo "<a class='mf-btn' href='" . mf_pl_esc($webdir . '/front/diversos.php') . "'>" . mf_pl_esc(__('Diversos', 'mafasa')) . "</a>";
echo "<a class='mf-btn mf-btn-primary' href='" . mf_pl_esc($webdir . '/front/planilha.php') . "'>" . mf_pl_esc(__('Planilha', 'mafasa')) . "</a>";
echo "</div>";

if ($error !== null) {
    echo "<div class='mf-warning' role='alert'>" . mf_pl_esc($error) . "</div>";
}

$choices = [];
$cies = [];
foreach ($entities as $id => $entity) {
    $choices[$id] = $entity['name'];
    $cies[$id] = InventorySheet::cieFor((string) $entity['name']);
}

echo "<style>
.mf-field label.mf-required::after { color: #c0392b; content: ' *'; }
.mf-tags { align-items: center; background: var(--tblr-bg-forms, #fff); border: 1px solid #d9e1ec; border-radius: 6px; cursor: text; display: flex; flex-wrap: wrap; gap: 6px; min-height: 38px; padding: 5px 8px; }
.mf-tags:focus-within { border-color: #0079bf; box-shadow: 0 0 0 2px rgba(0, 121, 191, .15); }
.mf-tags .mf-tag { align-items: center; background: #e4f0f6; border-radius: 6px; color: #0c4a6e; display: inline-flex; font-size: 13px; gap: 4px; line-height: 1.4; padding: 2px 4px 2px 9px; }
.mf-tags .mf-tag button { background: none; border: 0; border-radius: 4px; color: inherit; cursor: pointer; font-size: 16px; line-height: 1; padding: 2px 5px; }
.mf-tags .mf-tag button:hover { background: rgba(0, 0, 0, .1); }
.mf-field .mf-tags input#mf-pl-entry { background: transparent; border: 0; box-shadow: none; flex: 1 1 220px; height: 26px; min-height: 0; min-width: 0; outline: 0; padding: 0 4px; width: auto; }
.mf-tags-error { color: #c0392b; }
</style>";
echo "<form method='post' action='planilha.php' id='mf-planilha'>";
echo "<fieldset class='mf-filter-group'><legend>" . mf_pl_esc(__('Entidade', 'mafasa')) . "</legend><div class='mf-grid'>";
echo "<div class='mf-field mf-field-wide'><label>" . mf_pl_esc(__('Entidade do GLPI', 'mafasa')) . "</label>";
Dropdown::showFromArray('entity', [-1 => '-----'] + $choices, ['value' => isset($entities[$entityId]) ? $entityId : -1, 'width' => '100%']);
echo "<small id='mf-pl-cie' class='mf-page-info' aria-live='polite'></small></div>";
$input = static function (string $name, string $label, string $type, string $value, string $extra = ''): void {
    echo "<div class='mf-field'><label" . (str_contains($extra, 'required') ? " class='mf-required'" : '') . " for='mf-pl-" . $name . "'>" . mf_pl_esc($label) . "</label>"
        . "<input id='mf-pl-" . $name . "' name='" . $name . "' type='" . $type . "' value='" . mf_pl_esc($value) . "' " . $extra . "></div>";
};
$input('ure', __('URE / Diretoria', 'mafasa'), 'text', mf_pl_post('ure', 'JALES'), "maxlength='60'");
echo "</div></fieldset>";

echo "<fieldset class='mf-filter-group'><legend>" . mf_pl_esc(__('Dados da visita (obrigatórios; vão em todas as linhas)', 'mafasa')) . "</legend><div class='mf-grid'>";
$input('abertura', __('Data de abertura do chamado', 'mafasa'), 'date', mf_pl_post('abertura'), 'required');
$input('chamado', __('Número do chamado', 'mafasa'), 'text', mf_pl_post('chamado'), "maxlength='30' required pattern='.*\\S.*' title='Informe o número do chamado'");
$input('visita', __('Data da visita', 'mafasa'), 'date', mf_pl_post('visita'), 'required');
echo "<div class='mf-field'><label class='mf-required' for='mf-pl-status'>" . mf_pl_esc(__('Status da visita', 'mafasa')) . "</label><select id='mf-pl-status' name='status_visita' required>";
foreach ($visitStatuses as $option) {
    echo "<option value='" . mf_pl_esc($option) . "'" . (mf_pl_post('status_visita', 'Concluída') === $option ? ' selected' : '') . ">"
        . mf_pl_esc($option) . "</option>";
}
echo "</select></div>";
echo "<div class='mf-field mf-field-wide'><label class='mf-required' for='mf-pl-entry'>"
    . mf_pl_esc(__('Técnicos responsáveis (digite o e-mail e dê Enter; com mais de um, são alternados linha a linha)', 'mafasa')) . "</label>"
    . "<input id='mf-pl-tecnicos' name='tecnicos' type='hidden' value='" . mf_pl_esc(mf_pl_post('tecnicos')) . "'>"
    . "<div class='mf-tags' id='mf-pl-tags'><input id='mf-pl-entry' type='text' inputmode='email' autocomplete='off' spellcheck='false' placeholder='nome@apoiofde.sp.gov.br'></div>"
    . "<small id='mf-pl-tags-error' class='mf-tags-error' role='alert'></small></div>";
echo "</div></fieldset>";

echo "<div class='mf-actions'><button type='submit' name='gerar' value='1' class='mf-btn mf-btn-primary'>"
    . mf_pl_esc(__('Baixar planilha', 'mafasa')) . "</button></div>";
echo "<p class='mf-page-info'>" . mf_pl_esc(__('Abas: Equipamentos de Hardware, TVs e Educatrons, Equipamentos de Rede e Plataforma de Recarga. Só entram os equipamentos da própria entidade.', 'mafasa')) . "</p>";
Html::closeForm();

echo "<script>(function () {
    var cies = " . json_encode((object) $cies, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ";
    var form = document.getElementById('mf-planilha');
    var cie = document.getElementById('mf-pl-cie');
    var tech = document.getElementById('mf-pl-tecnicos');
    var select = form.querySelector('[name=entity]');
    function fill() {
        cie.textContent = Number(select.value) < 0 ? '' : (cies[select.value]
            ? 'CIE ' + cies[select.value]
            : 'Esta entidade não tem CIE cadastrado: a coluna CIE sairá vazia.');
    }
    if (window.jQuery) { window.jQuery(select).on('change', fill); } else { select.addEventListener('change', fill); }
    fill();
    // Técnicos: Enter, vírgula, ponto e vírgula, espaço ou Tab viram uma etiqueta; o campo oculto vai no envio.
    var box = document.getElementById('mf-pl-tags');
    var entry = document.getElementById('mf-pl-entry');
    var warn = document.getElementById('mf-pl-tags-error');
    var list = [];
    function draw() {
        box.querySelectorAll('.mf-tag').forEach(function (tag) { tag.remove(); });
        list.forEach(function (email, index) {
            var tag = document.createElement('span');
            tag.className = 'mf-tag';
            tag.textContent = email;
            var remove = document.createElement('button');
            remove.type = 'button';
            remove.textContent = '×';
            remove.setAttribute('aria-label', 'Remover ' + email);
            remove.addEventListener('click', function () { list.splice(index, 1); draw(); entry.focus(); });
            tag.appendChild(remove);
            box.insertBefore(tag, entry);
        });
        entry.placeholder = list.length ? '' : 'nome@apoiofde.sp.gov.br';
        tech.value = list.join(',');
        try { localStorage.setItem('mafasa_planilha_tecnicos', tech.value); } catch (e) {}
    }
    // Devolve true se tudo o que foi digitado virou etiqueta; o que for inválido continua no campo.
    function commit() {
        var bad = [];
        entry.value.split(/[\\s,;]+/).forEach(function (email) {
            email = email.toLowerCase();
            if (!email) { return; }
            if (!/^[^@\\s]+@(apoiofde|educacao)\\.sp\\.gov\\.br$/.test(email)) { bad.push(email); return; }
            if (list.indexOf(email) === -1) { list.push(email); }
        });
        entry.value = bad.join(' ');
        warn.textContent = bad.length ? 'Use um e-mail @apoiofde.sp.gov.br ou @educacao.sp.gov.br.' : '';
        draw();
        return bad.length === 0;
    }
    entry.addEventListener('keydown', function (event) {
        if (event.isComposing) { return; }
        if (event.key === 'Enter' || event.key === ',' || event.key === ';' || event.key === ' ') {
            event.preventDefault();
            commit();
        } else if (event.key === 'Backspace' && entry.value === '' && list.length) {
            list.pop();
            draw();
        }
    });
    entry.addEventListener('input', function () { warn.textContent = ''; });
    entry.addEventListener('paste', function () { setTimeout(function () { if (/[\\s,;]/.test(entry.value.trim())) { commit(); } }, 0); });
    entry.addEventListener('blur', commit);
    box.addEventListener('click', function (event) { if (event.target === box) { entry.focus(); } });
    form.addEventListener('submit', function (event) {
        if (!commit()) { event.preventDefault(); entry.focus(); return; }
        if (!list.length) {
            event.preventDefault();
            warn.textContent = 'Informe ao menos um técnico responsável.';
            entry.focus();
        }
    });
    // Os técnicos ficam lembrados só neste navegador.
    var saved = tech.value;
    try { saved = saved || localStorage.getItem('mafasa_planilha_tecnicos') || ''; } catch (e) {}
    entry.value = saved;
    commit();
})();</script>";
echo "</div>";
Html::footer();
