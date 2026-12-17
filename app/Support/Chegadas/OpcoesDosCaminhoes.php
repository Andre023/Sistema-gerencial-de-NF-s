<?php

namespace App\Support\Chegadas;

use App\Models\Configuracao;
use Carbon\CarbonImmutable;

/**
 * As opções da tela de Caminhões (Configurações › Caminhões, só o admin).
 *
 * Ficam na tabela `configuracoes` (chave/valor), como as da Campanha: nenhuma
 * tabela nova, e opção nova no futuro é só uma chave nova.
 *
 *   • notasNoInicio — o "Iniciar recebimento" mostra as notas do caminhão com
 *     caixinhas: quem está na doca confirma quais vieram, tira as que não
 *     vieram e junta notas de outra linha azul (outro fornecedor no mesmo
 *     caminhão). Desligada, o caminhão é a linha que o sistema montou.
 *   • esconderNumeros — não mostrar (nem carregar) o número das notas (NF) na
 *     tela nem na planilha: a linha mostra só o caminhão, as lojas e a
 *     situação. LIGADA de fábrica (decisão de 16/12/2026: "o importante é
 *     saber se o caminhão está na empresa e se já está recebendo"; o número
 *     fica para depois).
 *   • comecaEm — "começar do zero": a tela só mostra o que chegou a partir
 *     deste momento (e os recebimentos iniciados depois dele). Nada é apagado;
 *     "Mostrar tudo de novo" desfaz.
 */
final class OpcoesDosCaminhoes
{
    public const NOTAS_NO_INICIO  = 'caminhoes_notas_no_inicio';
    public const ESCONDER_NUMEROS = 'caminhoes_esconder_numeros';
    public const COMECA_EM        = 'caminhoes_comeca_em';

    public static function notasNoInicio(): bool
    {
        return Configuracao::obter(self::NOTAS_NO_INICIO, '1') === '1';
    }

    public static function esconderNumeros(): bool
    {
        return Configuracao::obter(self::ESCONDER_NUMEROS, '1') === '1';
    }

    public static function comecaEm(): ?CarbonImmutable
    {
        $valor = Configuracao::obter(self::COMECA_EM);

        return $valor ? CarbonImmutable::parse($valor) : null;
    }

    public static function definir(bool $notasNoInicio, bool $esconderNumeros): void
    {
        Configuracao::definir(self::NOTAS_NO_INICIO, $notasNoInicio ? '1' : '0');
        Configuracao::definir(self::ESCONDER_NUMEROS, $esconderNumeros ? '1' : '0');
    }

    /** "Começar do zero": a partir de agora. */
    public static function comecarAgora(): CarbonImmutable
    {
        $agora = CarbonImmutable::now()->startOfSecond();
        Configuracao::definir(self::COMECA_EM, $agora->toIso8601String());

        return $agora;
    }

    /** Desfaz o "começar do zero": a tela volta a mostrar tudo. */
    public static function mostrarTudo(): void
    {
        Configuracao::definir(self::COMECA_EM, null);
    }

    /** @return array{notasNoInicio: bool, esconderNumeros: bool, comecaEm: ?string} */
    public static function paraTela(): array
    {
        return [
            'notasNoInicio'   => self::notasNoInicio(),
            'esconderNumeros' => self::esconderNumeros(),
            'comecaEm'        => self::comecaEm()?->toIso8601String(),
        ];
    }
}
