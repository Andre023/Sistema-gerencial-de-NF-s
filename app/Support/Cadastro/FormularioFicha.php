<?php

namespace App\Support\Cadastro;

use App\Models\FichaFormulario;
use InvalidArgumentException;

/**
 * O formulário público da ficha: o padrão, a configuração do administrador e
 * a validação do que ele salva. Veio do Hiper Compras (fichaFormulario.js).
 *
 * Cada campo é { id, label, type, required, important, fullRow, options,
 * empresa? }. Os campos originais (razao, cnpj, ean…) mantêm a validação
 * própria; os criados pelo administrador têm id "extra_…".
 */
final class FormularioFicha
{
    public const SCHEMA_VERSION = 2;
    public const OPCOES_COMPRA = ['Caixa', 'Unidade', 'Quilo'];
    public const TIPOS_EXTRA = ['text', 'textarea', 'number', 'date', 'select'];
    public const CAMPOS_EMPRESA_PADRAO = ['razao', 'cnpj', 'gestor'];
    public const MAX_CAMPOS = 32;

    /** [id, rótulo, tipo, obrigatório, destaque] */
    private const BASE = [
        ['razao', 'Razão Social', 'text', true, true],
        ['cnpj', 'CNPJ', 'text', true, true],
        ['descricao', 'Descrição do Produto', 'text', true, false],
        ['marca', 'Marca do Produto', 'text', true, false],
        ['peso', 'Peso / Volume (Gramatura)', 'text', true, false],
        ['ean', 'Código de Barras (EAN)', 'text', true, true],
        ['dun', 'Código de Barras (DUN)', 'text', false, false],
        ['compra', 'Tipo de Faturamento', 'select', true, false],
        ['qtd', 'Quantidade da Caixa ou Quilo', 'number', false, false],
        ['ncm', 'Código NCM', 'text', true, true],
        ['codforn', 'Código do Fornecedor', 'text', true, true],
        ['custo', 'Preço de Custo', 'money', true, false],
        ['gestor', 'Gestor de Categorias', 'text', false, false],
    ];

    /** Campos originais que aceitam virar "texto longo". */
    private const ACEITAM_TEXTAREA = ['razao', 'descricao', 'marca', 'peso', 'codforn', 'gestor'];

    /** @return array<string, array> */
    public static function fixos(): array
    {
        $fixos = [];
        foreach (self::BASE as [$id, $label, $type, $required, $important]) {
            $fixos[$id] = [
                'id'        => $id,
                'label'     => $label,
                'type'      => $type,
                'required'  => $required,
                'important' => $important,
                'fullRow'   => $id === 'descricao',
                'options'   => $id === 'compra' ? self::OPCOES_COMPRA : [],
            ];
        }

        return $fixos;
    }

    public static function padrao(): array
    {
        return [
            'revision'         => 1,
            'schemaVersion'    => self::SCHEMA_VERSION,
            'titulo'           => 'Ficha de Cadastro de Produtos',
            'introducao'       => 'Preencha os dados do produto e envie para o setor de cadastro.',
            'aviso'            => 'Confira com cuidado NCM, EAN, Razão Social e Código do Fornecedor antes de enviar.',
            'fotosAtivas'      => true,
            'fotoHint'         => 'Envie uma foto da embalagem e outra do código de barras ou do rótulo.',
            'observacaoAtiva'  => true,
            'observacaoTitulo' => 'Observações importantes',
            'observacaoHint'   => 'Se o produto já tem cadastro e houve alteração, informe o que mudou.',
            'campos'           => array_values(self::fixos()),
        ];
    }

    /** Campos das fichas antigas, enviadas antes de existir a cópia do formulário. */
    public static function camposPadraoSemCnpj(): array
    {
        return array_values(array_filter(self::fixos(), fn(array $c) => $c['id'] !== 'cnpj'));
    }

    /** A configuração em vigor (com o número da revisão). */
    public static function atual(): array
    {
        $linha = FichaFormulario::query()->orderBy('id')->first();

        if (! $linha) {
            return self::padrao();
        }

        return self::atualizar(['revision' => $linha->revision] + ($linha->config ?? []));
    }

    /** Leva configurações antigas (schemaVersion 1) ao formato atual. */
    public static function atualizar(array $config): array
    {
        if (($config['schemaVersion'] ?? null) === self::SCHEMA_VERSION) {
            return $config;
        }

        $campos = $config['campos'] ?? [];

        if (! collect($campos)->contains(fn($c) => ($c['id'] ?? null) === 'cnpj')) {
            $posRazao = collect($campos)->search(fn($c) => ($c['id'] ?? null) === 'razao');
            array_splice($campos, $posRazao === false ? 0 : $posRazao + 1, 0, [self::fixos()['cnpj']]);
        }

        $campos = array_map(function (array $campo) {
            if ($campo['id'] === 'compra') {
                $campo['options'] = array_values(array_unique([...($campo['options'] ?? []), 'Quilo']));
            } elseif ($campo['id'] === 'descricao' && ! array_key_exists('fullRow', $campo)) {
                $campo['fullRow'] = true;
            }

            return $campo;
        }, $campos);

        return ['schemaVersion' => self::SCHEMA_VERSION, 'campos' => $campos] + $config;
    }

    /** Marca "dado da empresa" nos campos que não trazem a marcação (padrão: razão, CNPJ e comprador). */
    public static function comDadosDaEmpresa(array $campos): array
    {
        return array_map(function (array $campo) {
            if (is_bool($campo['empresa'] ?? null)) {
                return $campo;
            }

            return $campo + ['empresa' => in_array($campo['id'], self::CAMPOS_EMPRESA_PADRAO, true)
                || CompradoresDaFicha::ehCampoComprador($campo)];
        }, $campos);
    }

    /**
     * Confere e normaliza a configuração que o administrador salvou.
     *
     * @throws InvalidArgumentException com a mensagem para a tela
     */
    public static function validar(array $body): array
    {
        $campos = $body['campos'] ?? null;
        if (! is_array($campos) || count($campos) > self::MAX_CAMPOS) {
            throw new InvalidArgumentException('Informe os campos da ficha.');
        }

        $t = fn(string $chave) => trim((string) ($body[$chave] ?? ''));
        $titulo = $t('titulo');
        $introducao = $t('introducao');
        $aviso = $t('aviso');
        $fotoHint = $t('fotoHint');
        $observacaoTitulo = $t('observacaoTitulo');
        $observacaoHint = $t('observacaoHint');

        if ($titulo === '' || mb_strlen($titulo) > 100 || mb_strlen($introducao) > 300 || mb_strlen($aviso) > 600
            || mb_strlen($fotoHint) > 300 || mb_strlen($observacaoTitulo) > 100 || mb_strlen($observacaoHint) > 500) {
            throw new InvalidArgumentException('Confira o tamanho do título e dos textos.');
        }

        $fixos = self::fixos();
        $ids = [];
        $saida = [];

        foreach ($campos as $bruto) {
            $id = trim((string) ($bruto['id'] ?? ''));
            $label = trim((string) ($bruto['label'] ?? ''));

            if (! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $id) || isset($ids[$id]) || $label === '' || mb_strlen($label) > 80) {
                throw new InvalidArgumentException('Campos com identificador ou nome inválido/duplicado.');
            }
            $ids[$id] = true;
            $empresa = is_bool($bruto['empresa'] ?? null) ? ['empresa' => $bruto['empresa']] : [];

            if (isset($fixos[$id])) {
                $base = $fixos[$id];
                $type = in_array($id, self::ACEITAM_TEXTAREA, true) && ($bruto['type'] ?? null) === 'textarea' ? 'textarea' : $base['type'];
                $options = $base['options'];

                if ($id === 'compra') {
                    $options = $bruto['options'] ?? null;
                    if (! is_array($options) || $options === [] || array_diff($options, self::OPCOES_COMPRA) !== []
                        || count(array_unique($options)) !== count($options)) {
                        throw new InvalidArgumentException('Escolha opções válidas de faturamento.');
                    }
                    $options = array_values($options);
                }

                $saida[] = [
                    'id'        => $id,
                    'label'     => $label,
                    'type'      => $type,
                    'required'  => (bool) ($bruto['required'] ?? false),
                    'important' => (bool) ($bruto['important'] ?? false),
                    'fullRow'   => (bool) ($bruto['fullRow'] ?? false),
                    'options'   => $options,
                ] + $empresa;
                continue;
            }

            if (! str_starts_with($id, 'extra_') || ! in_array($bruto['type'] ?? null, self::TIPOS_EXTRA, true)) {
                throw new InvalidArgumentException('Tipo de campo personalizado inválido.');
            }

            $options = [];
            if ($bruto['type'] === 'select') {
                $options = array_map(fn($o) => trim((string) $o), is_array($bruto['options'] ?? null) ? $bruto['options'] : []);
            }
            if (count($options) > 30 || in_array('', $options, true) || collect($options)->contains(fn($o) => mb_strlen($o) > 80)
                || count(array_unique($options)) !== count($options) || ($bruto['type'] === 'select' && count($options) < 2)) {
                throw new InvalidArgumentException('As opções de seleção devem ser únicas e ter entre 2 e 30 itens.');
            }

            $saida[] = [
                'id'        => $id,
                'label'     => $label,
                'type'      => $bruto['type'],
                'required'  => (bool) ($bruto['required'] ?? false),
                'important' => (bool) ($bruto['important'] ?? false),
                'fullRow'   => (bool) ($bruto['fullRow'] ?? false),
                'options'   => array_values($options),
            ] + $empresa;
        }

        if ($saida === []) {
            throw new InvalidArgumentException('Informe os campos da ficha.');
        }

        return [
            'schemaVersion'    => self::SCHEMA_VERSION,
            'titulo'           => $titulo,
            'introducao'       => $introducao,
            'aviso'            => $aviso,
            'fotosAtivas'      => ($body['fotosAtivas'] ?? true) !== false,
            'fotoHint'         => $fotoHint,
            'observacaoAtiva'  => ($body['observacaoAtiva'] ?? true) !== false,
            'observacaoTitulo' => $observacaoTitulo,
            'observacaoHint'   => $observacaoHint,
            'campos'           => $saida,
        ];
    }

    /**
     * Valores dos campos personalizados ("extra_…").
     *
     * @return array{0: array<string,string>, 1: array<string,string>} [extras, erros]
     */
    public static function validarExtras(array $body, array $campos, bool $permitirVazio = false): array
    {
        $extras = [];
        $erros = [];
        $enviados = is_array($body['extras'] ?? null) ? $body['extras'] : [];

        foreach ($campos as $campo) {
            if (! str_starts_with($campo['id'], 'extra_')) {
                continue;
            }
            $valor = trim((string) ($enviados[$campo['id']] ?? ''));

            if (($campo['required'] ?? false) && $valor === '' && ! $permitirVazio) {
                $erros[$campo['id']] = 'Campo obrigatório.';
            } elseif (mb_strlen($valor) > 500) {
                $erros[$campo['id']] = 'Use até 500 caracteres.';
            } elseif ($valor !== '' && $campo['type'] === 'select' && ! in_array($valor, $campo['options'] ?? [], true)) {
                $erros[$campo['id']] = 'Selecione uma opção válida.';
            } elseif ($valor !== '' && $campo['type'] === 'number' && ! preg_match('/^\d+([.,]\d+)?$/', $valor)) {
                $erros[$campo['id']] = 'Informe um número válido.';
            } elseif ($valor !== '' && $campo['type'] === 'date' && ! self::dataValida($valor)) {
                $erros[$campo['id']] = 'Informe uma data válida.';
            }

            $extras[$campo['id']] = $valor;
        }

        return [$extras, $erros];
    }

    private static function dataValida(string $valor): bool
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valor, $m)) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
