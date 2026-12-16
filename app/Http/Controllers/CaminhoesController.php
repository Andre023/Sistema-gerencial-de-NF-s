<?php

namespace App\Http\Controllers;

use App\Events\ChegadasAtualizadas;
use App\Support\Chegadas\OpcoesDosCaminhoes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Configurações › Caminhões — só o admin (o Gate está no grupo de rotas).
 *
 * As opções da tela de Caminhões (ver OpcoesDosCaminhoes): mostrar as notas
 * no "Iniciar recebimento", não mostrar o número das notas e "começar do
 * zero". Cada mudança avisa as telas abertas, que buscam a lista de novo.
 */
class CaminhoesController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Configuracoes/Caminhoes', [
            'opcoes' => OpcoesDosCaminhoes::paraTela(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'notasNoInicio'   => ['required', 'boolean'],
            'esconderNumeros' => ['required', 'boolean'],
        ]);

        OpcoesDosCaminhoes::definir((bool) $dados['notasNoInicio'], (bool) $dados['esconderNumeros']);
        $this->avisarAsTelas();

        return back()->with('success', 'Opções dos caminhões salvas.');
    }

    /** "Começar do zero" (agora) ou "Mostrar tudo de novo". Nada é apagado. */
    public function comeco(Request $request): RedirectResponse
    {
        $dados = $request->validate(['acao' => ['required', 'in:agora,tudo']]);

        if ($dados['acao'] === 'agora') {
            $quando = OpcoesDosCaminhoes::comecarAgora();
            $mensagem = 'Pronto: a tela de Caminhões começa do zero, com o que chegar a partir de ' . $quando->timezone(config('app.timezone'))->format('d/m H:i') . '.';
        } else {
            OpcoesDosCaminhoes::mostrarTudo();
            $mensagem = 'A tela de Caminhões voltou a mostrar tudo.';
        }

        $this->avisarAsTelas();

        return back()->with('success', $mensagem);
    }

    private function avisarAsTelas(): void
    {
        rescue(fn() => event(new ChegadasAtualizadas(now()->toDateString())), report: true);
    }
}
