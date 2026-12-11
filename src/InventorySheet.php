<?php
/**
 * Planilha de inventário por entidade, no modelo da SEDUC.
 *
 * O arquivo sai do próprio modelo (resources/planilha-modelo.xlsx): só as linhas de dados são
 * escritas, então estilos, listas suspensas, validações e a aba oculta LISTAS ficam idênticos.
 */

namespace GlpiPlugin\Mafasa;

use RuntimeException;
use Throwable;
use ZipArchive;

class InventorySheet
{
    /** Colunas de cada aba, na ordem do modelo. */
    private const SHEETS = [
        1 => ['cie', 'ure', 'ambiente', 'categoria', 'fabricante', 'modelo', 'hostname', 'serie', 'controle', 'status',
            'avaliacao', 'descricao', 'abertura', 'chamado', 'visita', 'tecnico', 'status_visita', 'observacoes'],
        2 => ['cie', 'ure', 'ambiente', 'categoria', 'modelo', 'serie', 'status',
            'avaliacao', 'descricao', 'abertura', 'chamado', 'visita', 'tecnico', 'status_visita', 'observacoes'],
        3 => ['cie', 'ure', 'ambiente', 'categoria', 'fabricante', 'modelo', 'serie', 'status',
            'avaliacao', 'descricao', 'abertura', 'chamado', 'visita', 'tecnico', 'status_visita', 'observacoes'],
        4 => ['cie', 'ure', 'ambiente', 'fabricante', 'serie', 'status',
            'avaliacao', 'descricao', 'abertura', 'chamado', 'visita', 'tecnico', 'status_visita', 'observacoes'],
    ];

    /** Estilos do modelo (cellXfs): texto centralizado, texto puro, texto livre e data. */
    private const STYLES = ['serie' => 7, 'descricao' => 8, 'observacoes' => 8, 'abertura' => 9, 'visita' => 9];

    private const RATINGS = ['Bom', 'Desgaste natural', 'Mau uso', 'Dano físico', 'Obsoleto', 'Sem avaliação'];

    /** Status do GLPI (sem acento) => status da planilha. O que não estiver aqui sai como Disponível. */
    private const STATUS = [
        'garantia' => 'Chamado aberto', 'chamado aberto' => 'Chamado aberto',
        'danificado' => 'Danificado', 'inativo' => 'Danificado', 'com defeito' => 'Danificado',
        'inservivel' => 'Inservível', 'descartado' => 'Inservível', 'baixado' => 'Inservível',
        'manutencao' => 'Em manutenção', 'em manutencao' => 'Em manutenção',
        'aguardando peca' => 'Aguardando peça',
        'nao localizado' => 'Não localizado', 'extraviado' => 'Não localizado',
    ];

    public static function plain($value): string
    {
        $text = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $value)));
        return strtr($text, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i',
            'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c']);
    }

    private static function key($value): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', self::plain($value));
    }

    private static function pick($value, array $options): string
    {
        foreach ($options as $option) {
            if (self::plain($option) === self::plain($value)) {
                return $option;
            }
        }
        return '';
    }

    public static function status(string $state): string
    {
        return self::STATUS[self::plain($state)] ?? 'Disponível';
    }

    /** Técnicos responsáveis, intercalados linha a linha em cada aba. */
    public const TECHNICIANS = [
        'aryan.ferrari@apoiofde.sp.gov.br',
        'marco.masson@apoiofde.sp.gov.br',
        'gabriel.nsiqueira@apoiofde.sp.gov.br',
    ];

    /** Nome curto de cada técnico, para a escolha na tela. */
    public const TECHNICIAN_NAMES = [
        'aryan.ferrari@apoiofde.sp.gov.br'     => 'Aryan Ferrari',
        'marco.masson@apoiofde.sp.gov.br'      => 'Marco Masson',
        'gabriel.nsiqueira@apoiofde.sp.gov.br' => 'Gabriel Siqueira',
    ];

    /** Código CIE => escola. */
    private const CIES = [
        '28435' => 'Coripheu de Azevedo Marques',
        '27259' => 'José dos Santos',
        '30636' => 'Profª Maria Pereira de B. Benetoli',
        '30624' => 'João Rodrigues Fernandes',
        '27170' => 'Osvaldo Ramos',
        '27108' => 'Baptista Dolci',
        '30752' => 'Profª Vanir Ferrero Moraes',
        '27224' => 'Dom Artur Horsthuis',
        '985715' => 'Cel de Jales – EE “Dom Artur Horsthuis”',
        '27145' => 'Dr. Euphly Jalles',
        '27261' => 'Prof. Carlos de Arnaldo Silva',
        '49700' => 'Profª Sueli da Silveira Marin Batista',
        '27285' => 'Juvenal Giraldelli',
        '906104' => 'Profª Onélia Faggioni Moreira',
        '28332' => 'Antonio Marin Cruz',
        '27054' => 'Adelino Bertani',
        '28320' => 'Profª Maria Pilar Ortega Garcia',
        '28344' => 'Orestes Ferreira de Toledo',
        '27194' => 'Prefeito José Ribeiro',
        '27182' => 'Profª Zélia de Lourdes Zaccarelli Lopes',
        '28381' => 'Rubens de Oliveira Camargo',
        '27112' => 'Carlos Celso Lenarduzzi',
        '28393' => 'Prefeito Antonio Bezerra de Araújo',
        '28400' => 'Professor Itael de Mattos',
        '985806' => 'CEL de Santa Fé do Sul',
        '28289' => 'Profª Maria das Dores Ferreira Rocha',
        '27133' => 'Francisco Molina Molina',
        '28290' => 'Domingos Donato Rivelli',
        '27066' => 'Oscar Antônio da Costa',
        '30582' => 'Coronel Ernesto Schmidt',
        '28319' => 'Prof. José Joaquim dos Santos',
        '27248' => 'Professor Akio Satoru',
        '909993' => 'Profª Elide Apparecida Carlos',
        '27212' => 'José Teixeira do Amaral',
        '27169' => 'José Nogueira de Souza',
    ];

    /** Nome da escola para comparar: sem acento, aspas, "EE" no início e preposições; título abreviado. */
    private static function schoolKey(string $name): string
    {
        $words = preg_split('/[^a-z0-9]+/', str_replace('ª', '', self::plain($name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (($words[0] ?? '') === 'ee') {
            array_shift($words);
        }
        $short = ['professor' => 'prof', 'professora' => 'prof', 'profa' => 'prof', 'doutor' => 'dr', 'pref' => 'prefeito'];
        $words = array_map(static fn (string $word): string => $short[$word] ?? $word, $words);
        return implode(' ', array_diff($words, ['de', 'da', 'do', 'das', 'dos', 'e']));
    }

    /** Código CIE da escola ('' se a entidade não está na lista). Só vale nome igual, nunca parecido. */
    public static function cieFor(string $entityName): string
    {
        foreach (self::CIES as $cie => $school) {
            if (self::schoolKey($school) === self::schoolKey($entityName)) {
                return (string) $cie;
            }
        }
        return '';
    }

    /** "27054 - ADELINO BERTANI - INVENTÁRIO.xlsx" */
    public static function fileName(string $cie, string $entityName): string
    {
        $name = trim((string) preg_replace('/["“”\'\/\\\\:*?<>|]+/u', '', $entityName));
        $name = trim((string) preg_replace('/^EE\s+(?:de\s+)?/iu', '', $name));
        return ($cie !== '' ? $cie . ' - ' : '') . mb_strtoupper($name) . ' - INVENTÁRIO.xlsx';
    }

    /** Categoria, fabricante e modelo como aparecem nas listas do modelo, quando o equipamento está nelas. */
    public static function classify(array $lists, string $kind, string $brand, string $model, string $custom): array
    {
        $prefix = ['desktop' => 'Desktop', 'notebook' => 'Notebook', 'celular' => 'Smartphone', 'tablet' => 'Tablet'][$kind];
        $lists = array_filter($lists, static fn (string $category): bool => str_starts_with($category, $prefix), ARRAY_FILTER_USE_KEY);
        $chosen = self::pick($custom, array_keys($lists));
        $modelKey = self::key($model);
        $brandKey = self::key($brand);
        $best = null;
        foreach ($lists as $category => $brands) {
            foreach ($brands as $listBrand => $models) {
                $listBrandKey = self::key($listBrand);
                $sameBrand = $brandKey !== '' && (str_contains($brandKey, $listBrandKey) || str_contains($listBrandKey, $brandKey));
                foreach ($models as $listModel) {
                    $listKey = self::key($listModel);
                    $exact = $modelKey === $listKey;
                    if ($modelKey === '' || (!$exact && (strlen($listKey) < 4 || !str_contains($modelKey, $listKey)))) {
                        continue;
                    }
                    if (!$exact && !$sameBrand && $brandKey !== '') {
                        continue;
                    }
                    // O mesmo modelo pode estar em duas categorias (N6440): vale a do cadastro, depois Multiplica.
                    $score = [$category === $chosen ? 1 : 0, $exact ? 1 : 0, $sameBrand ? 1 : 0,
                        strlen($listKey), $category === 'Notebook Multiplica' ? 1 : 0];
                    if ($best === null || $score > $best[0]) {
                        $best = [$score, $category, (string) $listBrand, $listModel];
                    }
                }
            }
        }
        if ($best !== null && ($chosen === '' || $best[1] === $chosen)) {
            return [$best[1], $best[2], $best[3]];
        }

        // Fora da lista: fica o nome do GLPI (o modelo aceita, só avisa) e a categoria em que o fabricante existe.
        $category = $chosen;
        if ($category === '') {
            $order = ['desktop' => ['Desktop', 'Desktop Legado'], 'notebook' => ['Notebook Sala de Aula', 'Notebook Legado'],
                'celular' => ['Smartphone'], 'tablet' => ['Tablet']][$kind];
            $category = end($order);
            foreach ($order as $option) {
                foreach (array_keys($lists[$option] ?? []) as $listBrand) {
                    if ($brandKey !== '' && str_contains($brandKey, self::key($listBrand))) {
                        $category = $option;
                        break 2;
                    }
                }
            }
        }
        foreach (array_keys($lists[$category] ?? []) as $listBrand) {
            if ($brandKey !== '' && str_contains($brandKey, self::key($listBrand))) {
                $brand = (string) $listBrand;
                break;
            }
        }
        return [$category, $brand, $model];
    }

    /** Equipamento do GLPI => [aba, linha]; null se não entra na planilha. */
    public static function mapRow(array $lists, string $kind, array $asset): ?array
    {
        $row = [
            'ambiente'    => self::pick($asset['ambiente'] ?? '', ['Pedagógico', 'Administrativo', 'Corredor', 'Sala de Servidores', 'Outros'])
                ?: trim((string) ($asset['ambiente'] ?? '')),
            'fabricante'  => trim((string) ($asset['brand'] ?? '')),
            'modelo'      => trim((string) ($asset['model'] ?? '')),
            'hostname'    => trim((string) ($asset['hostname'] ?? '')),
            'serie'       => trim((string) ($asset['serial'] ?? '')) ?: (trim((string) ($asset['imei'] ?? '')) ?: 'S/N'),
            // ID de controle interno da UE sai sempre em branco.
            'controle'    => '',
            'status'      => self::status((string) ($asset['state'] ?? '')),
            'avaliacao'   => self::pick($asset['rating'] ?? '', self::RATINGS) ?: 'Sem avaliação',
            'descricao'   => mb_substr(trim((string) ($asset['note'] ?? '')), 0, 500),
            'observacoes' => mb_substr(trim((string) ($asset['comment'] ?? '')), 0, 500),
        ];
        $custom = (string) ($asset['category'] ?? '');
        switch ($kind) {
            case 'desktop':
            case 'notebook':
            case 'celular':
            case 'tablet':
                [$row['categoria'], $row['fabricante'], $row['modelo']]
                    = self::classify($lists, $kind, $row['fabricante'], $row['modelo'], $custom);
                return [1, $row];

            case 'televisao':
                $row['categoria'] = str_contains(self::plain($custom . ' ' . ($asset['type'] ?? '') . ' ' . $row['modelo']), 'educatron')
                    ? 'Educatron' : 'TV';
                $full = trim($row['fabricante'] . ' ' . $row['modelo']);
                if (preg_match('/\blg\b/', self::plain($full)) && str_contains($full, '43')) {
                    $row['modelo'] = 'TV LG 43"';
                } else {
                    // A lista só tem "TV LG 43" e OUTRO: o modelo de verdade vai na descrição, como no exemplo.
                    $row['modelo'] = 'OUTRO';
                    $row['descricao'] = mb_substr(implode(' - ', array_filter([self::key($full) === 'outro' ? '' : $full, $row['descricao']], 'strlen')), 0, 500);
                }
                return [2, $row];

            case 'accesspoint':
                // O tipo "Access Point" já está na lista do modelo; técnico em branco.
                // O campo Observação do ativo traz "Local Físico | Local SED | Switch | Porta" (página dos técnicos);
                // a descrição sai "SWH03-ANDAR - PT 16 - Local Físico - Local SED" e o resto vai para Observações.
                $row['categoria'] = 'Access Point';
                $labels = ['Switch: ' => '', 'Porta: ' => '', 'Local Físico: ' => '', 'Local SED: ' => ''];
                $other  = [];
                foreach (explode('|', (string) ($asset['note'] ?? '')) as $part) {
                    $part = trim($part);
                    foreach ($labels as $label => $found) {
                        if (str_starts_with($part, $label)) {
                            $labels[$label] = trim(substr($part, strlen($label)));
                            continue 2;
                        }
                    }
                    if ($part !== '') {
                        $other[] = $part;
                    }
                }
                $description = implode(' - ', array_filter([
                    $labels['Switch: '], $labels['Porta: '] !== '' ? 'PT ' . $labels['Porta: '] : '',
                    $labels['Local Físico: '], $labels['Local SED: '],
                ], 'strlen'));
                $row['descricao'] = mb_substr($description !== '' ? $description : 'Access Point', 0, 500);
                $row['observacoes'] = mb_substr(implode(' - ', array_filter([implode(' | ', $other), trim((string) ($asset['comment'] ?? ''))], 'strlen')), 0, 500);
                $row['sem_tecnico'] = true;
                return [3, $row];

            case 'switch':
            case 'firewall':
            case 'rackderede':
            case 'nobreak':
                $row['categoria'] = ['switch' => 'Switch', 'firewall' => 'Firewall',
                    'rackderede' => 'Rack de Rede', 'nobreak' => 'Nobreak'][$kind];
                return [3, $row];

            case 'plataformaderecarga':
                return [4, $row];
        }
        return null;
    }

    /** Equipamentos da entidade por aba. Só tipos que o perfil pode ver no GLPI. */
    public static function collect(int $entityId): array
    {
        global $DB;

        $lists = self::lists();
        $sheets = [1 => [], 2 => [], 3 => [], 4 => []];
        $add = static function (string $kind, array $asset) use (&$sheets, $lists): void {
            $mapped = self::mapRow($lists, $kind, $asset);
            if ($mapped !== null) {
                $sheets[$mapped[0]][] = $mapped[1];
            }
        };

        if ($DB->tableExists('glpi_assets_assets') && $DB->tableExists('glpi_assets_assetdefinitions')) {
            $order = ['desktop', 'notebook', 'tablet', 'celular', 'televisao', 'switch', 'accesspoint', 'firewall',
                'rackderede', 'nobreak', 'plataformaderecarga'];
            $definitions = [];
            foreach ($DB->request(['SELECT' => ['id', 'system_name'], 'FROM' => 'glpi_assets_assetdefinitions']) as $definition) {
                $kind = self::key($definition['system_name']);
                if (in_array($kind, $order, true) && self::canViewType((string) $definition['system_name'])) {
                    $definitions[$kind] = (int) $definition['id'];
                }
            }
            foreach ($order as $kind) {
                if (!isset($definitions[$kind])) {
                    continue;
                }
                $fields = self::customFields($definitions[$kind]);
                foreach ($DB->request([
                    'SELECT'    => ['a.name AS name', 'a.serial AS serial', 'a.otherserial AS otherserial', 'a.comment AS comment',
                        'a.custom_fields AS custom_fields', 's.name AS state', 'm.name AS brand', 'mo.name AS model', 't.name AS type'],
                    'FROM'      => 'glpi_assets_assets AS a',
                    'LEFT JOIN' => [
                        'glpi_states AS s'              => ['ON' => ['a' => 'states_id', 's' => 'id']],
                        'glpi_manufacturers AS m'       => ['ON' => ['a' => 'manufacturers_id', 'm' => 'id']],
                        'glpi_assets_assetmodels AS mo' => ['ON' => ['a' => 'assets_assetmodels_id', 'mo' => 'id']],
                        'glpi_assets_assettypes AS t'   => ['ON' => ['a' => 'assets_assettypes_id', 't' => 'id']],
                    ],
                    'WHERE'     => ['a.assets_assetdefinitions_id' => $definitions[$kind], 'a.entities_id' => $entityId,
                        'a.is_deleted' => 0, 'a.is_template' => 0],
                    'ORDER'     => ['mo.name ASC', 'a.serial ASC', 'a.id ASC'],
                ]) as $asset) {
                    $custom = json_decode((string) ($asset['custom_fields'] ?? ''), true);
                    $values = [];
                    foreach ($fields as $fieldId => $field) {
                        $value = is_array($custom) ? ($custom[$fieldId] ?? '') : '';
                        $value = is_array($value) ? ($value[0] ?? '') : $value;
                        $values[$field['name']] = $field['options'] !== null
                            ? (string) ($field['options'][(int) $value] ?? '') : (is_scalar($value) ? (string) $value : '');
                    }
                    $add($kind, [
                        'ambiente' => $values['ambiente'] ?? '',
                        'rating'   => $values['avaliacao_tecnica'] ?? '',
                        'category' => $values['categoria_equipamento'] ?? '',
                        'note'     => ($values['observacao'] ?? '') ?: ($values['observacoes'] ?? ''),
                        'imei'     => $values['imei'] ?? '',
                        'hostname' => $values['hostname'] ?? '',
                    ] + $asset);
                }
            }
        }

        // Tipos nativos do GLPI.
        foreach ([['Computer', 'glpi_computers', 'computer', 'desktop'], ['Phone', 'glpi_phones', 'phone', 'celular']] as [$class, $table, $name, $kind]) {
            if (!$DB->tableExists($table) || !class_exists($class) || !$class::canView()) {
                continue;
            }
            foreach ($DB->request([
                'SELECT'    => ['a.name AS name', 'a.serial AS serial', 'a.otherserial AS otherserial', 'a.comment AS comment',
                    's.name AS state', 'm.name AS brand', 'mo.name AS model', 't.name AS type'],
                'FROM'      => $table . ' AS a',
                'LEFT JOIN' => [
                    'glpi_states AS s'                  => ['ON' => ['a' => 'states_id', 's' => 'id']],
                    'glpi_manufacturers AS m'           => ['ON' => ['a' => 'manufacturers_id', 'm' => 'id']],
                    'glpi_' . $name . 'models AS mo'    => ['ON' => ['a' => $name . 'models_id', 'mo' => 'id']],
                    'glpi_' . $name . 'types AS t'      => ['ON' => ['a' => $name . 'types_id', 't' => 'id']],
                ],
                'WHERE'     => ['a.entities_id' => $entityId, 'a.is_deleted' => 0, 'a.is_template' => 0],
                'ORDER'     => ['mo.name ASC', 'a.serial ASC', 'a.id ASC'],
            ]) as $asset) {
                $isNotebook = $class === 'Computer' && preg_match('/notebook|laptop|chromebook|portatil/', self::plain($asset['type']));
                $add($isNotebook ? 'notebook' : $kind, ['hostname' => $class === 'Computer' ? (string) $asset['name'] : ''] + $asset);
            }
        }

        return $sheets;
    }

    private static function canViewType(string $systemName): bool
    {
        try {
            $definition = \Glpi\Asset\AssetDefinitionManager::getInstance()->getDefinition($systemName);
            $class = $definition ? $definition->getAssetClassName() : '';
            return $class !== '' && class_exists($class) && (bool) $class::canView();
        } catch (Throwable $e) {
            return false;
        }
    }

    /** id do campo => nome interno e, se for lista suspensa, as opções (id => nome). */
    private static function customFields(int $definitionId): array
    {
        global $DB;

        $out = [];
        if (!$DB->tableExists('glpi_assets_customfielddefinitions')) {
            return $out;
        }
        foreach ($DB->request([
            'SELECT' => ['id', 'system_name', 'type', 'itemtype'],
            'FROM'   => 'glpi_assets_customfielddefinitions',
            'WHERE'  => ['assets_assetdefinitions_id' => $definitionId],
        ]) as $field) {
            $options = null;
            $itemtype = (string) ($field['itemtype'] ?? '');
            if (str_ends_with((string) $field['type'], '\\DropdownType') && $itemtype !== '' && class_exists($itemtype)) {
                $options = [];
                foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => getTableForItemType($itemtype)]) as $option) {
                    $options[(int) $option['id']] = (string) $option['name'];
                }
            }
            $out[(int) $field['id']] = ['name' => (string) $field['system_name'], 'options' => $options];
        }
        return $out;
    }

    private static function lists(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../resources/planilha-listas.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** Data AAAA-MM-DD => número de série do Excel ('' se vazia). */
    public static function excelDate(string $date): string
    {
        if ($date === '') {
            return '';
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
        if ($day === false || $day->format('Y-m-d') !== $date) {
            throw new RuntimeException('Data inválida.');
        }
        return (string) (intdiv($day->getTimestamp(), 86400) + 25569);
    }

    private static function column(int $index): string
    {
        return chr(64 + $index);
    }

    private static function xml(string $value): string
    {
        $value = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value);
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * Gera o arquivo e devolve o caminho temporário (quem chama apaga).
     *
     * @param array<int,array> $sheets  resultado de collect()
     * @param array            $common  cie, ure, abertura, chamado, visita, status_visita (iguais em todas as linhas)
     * @param string[]         $technicians  e-mails, alternados linha a linha
     */
    public static function build(array $sheets, array $common, array $technicians): string
    {
        $file = tempnam(sys_get_temp_dir(), 'mafasa_');
        if ($file === false || !copy(__DIR__ . '/../resources/planilha-modelo.xlsx', $file)) {
            throw new RuntimeException('Não foi possível criar o arquivo temporário.');
        }
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) {
            unlink($file);
            throw new RuntimeException('Não foi possível abrir o modelo da planilha.');
        }
        $workbook = (string) $zip->getFromName('xl/workbook.xml');
        foreach (self::SHEETS as $number => $columns) {
            $rows = array_values($sheets[$number] ?? []);
            // Aba sem equipamentos: uma linha vazia formatada, como no modelo.
            $last = max(2, count($rows) + 1);
            $xml = '';
            for ($line = 2; $line <= $last; $line++) {
                $data = $rows[$line - 2] ?? null;
                if ($data !== null) {
                    $data = $common + $data;
                    $data['tecnico'] = $technicians === [] || !empty($data['sem_tecnico'])
                        ? '' : $technicians[($line - 2) % count($technicians)];
                }
                $xml .= '<row r="' . $line . '"' . ($number === 1 ? ' ht="18" customHeight="1"' : '') . '>';
                foreach ($columns as $index => $key) {
                    $ref = self::column($index + 1) . $line;
                    $style = self::STYLES[$key] ?? 6;
                    $value = (string) ($data[$key] ?? '');
                    $numeric = in_array($key, ['cie', 'abertura', 'visita'], true) && ctype_digit($value);
                    if ($value === '') {
                        $xml .= '<c r="' . $ref . '" s="' . $style . '"/>';
                    } elseif ($numeric) {
                        $xml .= '<c r="' . $ref . '" s="' . $style . '"><v>' . $value . '</v></c>';
                    } else {
                        // Texto embutido nunca é interpretado como fórmula pelo Excel.
                        $xml .= '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . self::xml($value) . '</t></is></c>';
                    }
                }
                if ($number === 1) {
                    // Colunas ocultas que alimentam as listas de fabricante e modelo.
                    $xml .= '<c r="T' . $line . '" s="3" t="str"><f>IFERROR(VLOOKUP(D' . $line . ',MAP_FAB,2,0),"")</f><v></v></c>'
                        . '<c r="U' . $line . '" s="3" t="str"><f>IFERROR(VLOOKUP(D' . $line . '&amp;"|"&amp;E' . $line . ',MAP_MOD,2,0),"")</f><v></v></c>';
                }
                $xml .= '</row>';
            }
            $name = 'xl/worksheets/sheet' . $number . '.xml';
            $sheet = str_replace(['{{ROWS}}', '{{LAST}}'], [$xml, (string) $last], (string) $zip->getFromName($name));
            $workbook = str_replace('{{LAST' . $number . '}}', (string) $last, $workbook);
            $zip->addFromString($name, $sheet);
        }
        $zip->addFromString('xl/workbook.xml', $workbook);
        if (!$zip->close()) {
            unlink($file);
            throw new RuntimeException('Não foi possível gravar a planilha.');
        }
        return $file;
    }
}
