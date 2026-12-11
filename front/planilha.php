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
        // CEL (Centro de Estudos de Línguas) não tem planilha de inventário própria.
        if (preg_match('/^CEL\b/iu', trim((string) $entity['name']))) {
            continue;
        }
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
        if (!in_array($visitStatus, $visitStatuses, true)) {
            throw new RuntimeException('Status da visita inválido.');
        }
        $common = [
            'cie'           => $cie,
            'ure'           => 'JALES', // URE fixa
            'abertura'      => InventorySheet::excelDate(mf_pl_post('abertura')),
            'chamado'       => $ticket,
            'visita'        => InventorySheet::excelDate(mf_pl_post('visita')),
            'status_visita' => $visitStatus,
        ];
        $sheets = InventorySheet::collect($entityId);
        if (array_sum(array_map('count', $sheets)) === 0) {
            throw new RuntimeException('Nenhum equipamento encontrado nesta entidade (ou seu perfil não pode vê-los).');
        }
        // Técnico: vazio intercala os três linha a linha; um e-mail põe só ele em todas as linhas.
        $technician = mf_pl_post('tecnico');
        if ($technician !== '' && !in_array($technician, InventorySheet::TECHNICIANS, true)) {
            throw new RuntimeException('Técnico inválido.');
        }
        $file = InventorySheet::build($sheets, $common, $technician !== '' ? [$technician] : InventorySheet::TECHNICIANS);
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
.mf-sheet { background: #fff; border: 1px solid var(--mf-border); border-radius: 12px; box-shadow: 0 2px 12px rgba(26, 55, 90, .05); max-width: 1120px; }
.mf-sheet-section { padding: 22px 24px; }
.mf-sheet-section + .mf-sheet-section { border-top: 1px solid var(--mf-border); }
.mf-sheet-title { align-items: center; display: flex; gap: 12px; margin-bottom: 18px; }
.mf-sheet-title > .ti { align-items: center; background: var(--mf-blue-soft); border-radius: 10px; color: var(--mf-blue); display: flex; flex: none; font-size: 20px; height: 40px; justify-content: center; width: 40px; }
.mf-sheet-title h3 { color: #17253b; font-size: 1rem; font-weight: 700; margin: 0; }
.mf-sheet-title p { color: var(--mf-gray); font-size: .82rem; margin: 2px 0 0; }
.mf-sheet-title .mf-sheet-import { align-items: center; display: inline-flex; font-weight: 600; gap: 8px; margin-left: auto; min-height: 40px; padding: 0 18px; text-decoration: none; }
.mf-sheet-title .mf-sheet-import .ti { font-size: 18px; }
.mf-sheet-grid { display: grid; gap: 16px; grid-template-columns: repeat(4, minmax(0, 1fr)); }
.mf-sheet-grid .is-wide { grid-column: 1 / -1; }
.mf-sheet .mf-field { gap: 6px; min-width: 0; }
.mf-sheet .mf-field > label { font-weight: 600; margin: 0; }
.mf-sheet .mf-field > label.mf-required::after { color: #c0392b; content: ' *'; }
.mf-sheet .mf-field > input, .mf-sheet .mf-field > select { border: 1px solid var(--mf-border); border-radius: 8px; box-sizing: border-box; height: 42px; min-height: 42px; width: 100%; }
/* O GLPI pinta de vermelho todo obrigatório vazio; aqui só depois de tentar baixar. */
.mf-sheet .mf-field > input:required:not(:valid), .mf-sheet .mf-field > select:required:not(:valid) { border: 1px solid var(--mf-border) !important; }
.mf-sheet.is-checked .mf-field > input:required:not(:valid) { border-color: #e5484d !important; }
.mf-sheet .mf-field > input:focus, .mf-sheet .mf-field > select:focus { border-color: var(--mf-blue); box-shadow: 0 0 0 3px var(--mf-blue-soft); }
.mf-sheet .select2-container .select2-selection--single { align-items: center; border: 1px solid var(--mf-border); border-radius: 8px; display: flex; min-height: 42px; }
.mf-sheet .select2-container .select2-selection__rendered { width: 100%; }
.mf-sheet-cie { align-items: center; border-radius: 999px; display: inline-flex; font-size: .8rem; font-weight: 600; gap: 6px; padding: 3px 11px; width: fit-content; }
.mf-sheet-cie:empty { display: none; }
.mf-sheet-cie.is-ok { background: #e3f6ec; color: #14683f; }
.mf-sheet-cie.is-missing { background: #fff6e0; color: #8a5a00; }
.mf-sheet-cie.is-error { background: #fdeaea; color: #b3261e; }
.mf-sheet-foot { align-items: center; background: #f8fafd; border-radius: 0 0 12px 12px; border-top: 1px solid var(--mf-border); display: flex; flex-wrap: wrap; gap: 14px 24px; justify-content: space-between; padding: 16px 24px; }
.mf-sheet-foot p { color: var(--mf-gray); flex: 1 1 340px; font-size: .82rem; line-height: 1.5; margin: 0; }
.mf-sheet-foot .mf-btn { align-items: center; display: inline-flex; font-weight: 600; gap: 8px; min-height: 42px; padding: 0 20px; }
.mf-sheet-foot .mf-btn .ti { font-size: 18px; }
@media (max-width: 900px) { .mf-sheet-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } .mf-sheet-grid .is-wide { grid-column: 1 / -1; } }
@media (max-width: 560px) { .mf-sheet-grid { grid-template-columns: minmax(0, 1fr); } .mf-sheet-section, .mf-sheet-foot { padding: 18px 16px; } .mf-sheet-foot .mf-btn { justify-content: center; width: 100%; } }
</style>";
$input = static function (string $name, string $label, string $type, string $value, string $extra = ''): void {
    echo "<div class='mf-field'><label" . (str_contains($extra, 'required') ? " class='mf-required'" : '') . " for='mf-pl-" . $name . "'>" . mf_pl_esc($label) . "</label>"
        . "<input class='form-control' id='mf-pl-" . $name . "' name='" . $name . "' type='" . $type . "' value='" . mf_pl_esc($value) . "' " . $extra . "></div>";
};
$title = static function (string $icon, string $heading, string $text, string $extra = ''): void {
    echo "<div class='mf-sheet-title'><i class='ti " . $icon . "' aria-hidden='true'></i><div><h3>" . mf_pl_esc($heading)
        . "</h3><p>" . mf_pl_esc($text) . "</p></div>" . $extra . "</div>";
};

echo "<form method='post' action='planilha.php' id='mf-planilha' class='mf-sheet'>";
echo "<div class='mf-sheet-section'>";
global $CFG_GLPI;
// Importar: leva ao Cadastro de Inventario, que recebe a planilha preenchida.
$title('ti-school', __('Escola', 'mafasa'), __('Só entram os equipamentos da própria entidade.', 'mafasa'),
    "<a class='mf-btn mf-sheet-import' href='" . mf_pl_esc(($CFG_GLPI['root_doc'] ?? '') . '/plugins/cadastroativos/Cadastro') . "'>"
    . "<i class='ti ti-upload' aria-hidden='true'></i> " . mf_pl_esc(__('Importar', 'mafasa')) . "</a>");
echo "<div class='mf-sheet-grid'>";
echo "<div class='mf-field is-wide'><label class='mf-required'>" . mf_pl_esc(__('Entidade do GLPI', 'mafasa')) . "</label>";
Dropdown::showFromArray('entity', [-1 => '-----'] + $choices, ['value' => isset($entities[$entityId]) ? $entityId : -1, 'width' => '100%']);
echo "<span id='mf-pl-cie' class='mf-sheet-cie' aria-live='polite'></span></div>";
echo "</div></div>";

echo "<div class='mf-sheet-section'>";
$title('ti-calendar-check', __('Dados da visita', 'mafasa'), __('Vão em todas as linhas da planilha.', 'mafasa'));
echo "<div class='mf-sheet-grid'>";
$input('abertura', __('Abertura do chamado', 'mafasa'), 'date', mf_pl_post('abertura'), 'required');
$input('chamado', __('Número do chamado', 'mafasa'), 'text', mf_pl_post('chamado'), "maxlength='30' required pattern='.*\\S.*' title='Informe o número do chamado' autocomplete='off'");
$input('visita', __('Data da visita', 'mafasa'), 'date', mf_pl_post('visita'), 'required');
echo "<div class='mf-field'><label class='mf-required' for='mf-pl-status'>" . mf_pl_esc(__('Status da visita', 'mafasa')) . "</label><select id='mf-pl-status' class='form-select' name='status_visita' required>";
foreach ($visitStatuses as $option) {
    echo "<option value='" . mf_pl_esc($option) . "'" . (mf_pl_post('status_visita', 'Concluída') === $option ? ' selected' : '') . ">"
        . mf_pl_esc($option) . "</option>";
}
echo "</select></div>";
echo "<div class='mf-field is-wide'><label for='mf-pl-tecnico'>" . mf_pl_esc(__('Técnico', 'mafasa')) . "</label><select id='mf-pl-tecnico' class='form-select' name='tecnico'>";
echo "<option value=''>" . mf_pl_esc(__('Intercalar os técnicos (um por linha)', 'mafasa')) . "</option>";
foreach (InventorySheet::TECHNICIANS as $email) {
    $label = InventorySheet::TECHNICIAN_NAMES[$email] ?? $email;
    echo "<option value='" . mf_pl_esc($email) . "'" . (mf_pl_post('tecnico') === $email ? ' selected' : '') . ">"
        . mf_pl_esc(sprintf(__('Só %s', 'mafasa'), $label)) . "</option>";
}
echo "</select></div>";
echo "</div></div>";

echo "<div class='mf-sheet-foot'><p>" . mf_pl_esc(__('O arquivo traz as abas Equipamentos de Hardware, TVs e Educatrons, Equipamentos de Rede e Plataforma de Recarga.', 'mafasa')) . "</p>"
    . "<button type='submit' name='gerar' value='1' class='mf-btn mf-btn-primary'><i class='ti ti-download' aria-hidden='true'></i> "
    . mf_pl_esc(__('Baixar planilha', 'mafasa')) . "</button></div>";
Html::closeForm();

echo "<script>(function () {
    var cies = " . json_encode((object) $cies, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ";
    var form = document.getElementById('mf-planilha');
    var cie = document.getElementById('mf-pl-cie');
    var select = form.querySelector('[name=entity]');
    function show(kind, text) {
        cie.className = 'mf-sheet-cie is-' + kind;
        cie.textContent = text;
    }
    function fill() {
        if (Number(select.value) < 0) { show('ok', ''); return; }
        if (cies[select.value]) { show('ok', 'CIE ' + cies[select.value]); return; }
        show('missing', 'Sem CIE cadastrado: a coluna CIE sairá vazia');
    }
    if (window.jQuery) { window.jQuery(select).on('change', fill); } else { select.addEventListener('change', fill); }
    fill();
    form.querySelector('[name=gerar]').addEventListener('click', function (event) {
        form.classList.add('is-checked');
        if (Number(select.value) < 0) {
            event.preventDefault();
            show('error', 'Selecione a entidade');
            cie.scrollIntoView({ block: 'center' });
        }
    });
})();</script>";
echo "</div>";
Html::footer();
