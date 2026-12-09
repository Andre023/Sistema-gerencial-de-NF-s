<?php

namespace App\Support\Solicitacoes;

use App\Models\Solicitacao;
use App\Models\SolicitacaoSetor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Quem está logado como setor neste navegador.
 *
 * A senha do setor é dividida por várias pessoas, então trocar a senha precisa
 * tirar TODO MUNDO que entrou com a antiga (alguém saiu do setor, por exemplo).
 * Por isso a sessão guarda uma marca da senha do dia em que entrou; senha
 * trocada, a marca não bate e a sessão cai. O "manter conectado" também cai,
 * porque a troca de senha sorteia um remember_token novo.
 *
 * O login de setor convive com a conta do sistema no mesmo navegador: são dois
 * guards, e sair de um não tira do outro.
 */
class SessaoDoSetor
{
    private const CHAVE = 'solicitacoes_setor_marca';

    public static function atual(Request $request): ?SolicitacaoSetor
    {
        $guard = Auth::guard('setor');
        /** @var SolicitacaoSetor|null $setor */
        $setor = $guard->user();
        if (! $setor) {
            return null;
        }

        $marca = self::marca($setor);
        $naSessao = $request->session()->get(self::CHAVE);

        if (! $setor->ativo || ($naSessao !== null && ! hash_equals($naSessao, $marca))) {
            self::sair($request);

            return null;
        }

        // Voltou pelo "manter conectado" (a sessão expirou, o cookie não):
        // o cookie só vale se o remember_token não mudou, então a senha é a mesma.
        if ($naSessao === null) {
            $request->session()->put(self::CHAVE, $marca);
        }

        return $setor;
    }

    public static function entrar(Request $request, SolicitacaoSetor $setor, bool $lembrar): void
    {
        // O login já troca o id da sessão (contra fixação de sessão) sem apagar
        // o resto: quem também está com a conta do sistema aberta continua nela.
        Auth::guard('setor')->login($setor, $lembrar);
        $request->session()->put(self::CHAVE, self::marca($setor));
    }

    public static function sair(Request $request): void
    {
        // logoutCurrentDevice, e não logout: o logout comum sorteia outro
        // remember_token, e quem clica "Sair" num computador derrubaria o
        // "manter conectado" de todos os outros computadores do setor.
        Auth::guard('setor')->logoutCurrentDevice();
        $request->session()->forget(self::CHAVE);
    }

    /** Senha nova: quem entrou com a antiga sai, inclusive do "manter conectado". */
    public static function trocarSenha(SolicitacaoSetor $setor, string $senha): void
    {
        $setor->password = $senha;
        $setor->setRememberToken(Str::random(60));
        $setor->save();
    }

    /** O resumo para a barra do sistema e para o painel: quem é e quanto há na fila. */
    public static function resumo(Request $request): ?array
    {
        $setor = self::atual($request);
        if (! $setor) {
            return null;
        }

        return [
            'id'      => $setor->id,
            'nome'    => $setor->nome,
            'abertas' => Solicitacao::where('setor_id', $setor->id)->where('status', Solicitacao::ABERTA)->count(),
        ];
    }

    private static function marca(SolicitacaoSetor $setor): string
    {
        return hash('sha256', (string) $setor->getAuthPassword());
    }
}
