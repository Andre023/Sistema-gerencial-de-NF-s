<?php

namespace App\Http\Controllers\Cadastro;

use App\Http\Controllers\Controller;
use App\Models\FichaFormulario;
use App\Support\Cadastro\FormularioFicha;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Editor do formulário público (só admin). Veio do Hiper Compras.
 *
 * Cada linha é um campo: renomear, destacar, ocupar a linha inteira, marcar
 * como dado da empresa, mudar de lugar, tirar ou criar campos novos. As fichas
 * já recebidas guardam uma cópia dos campos com que foram enviadas, então a
 * mudança vale só para as próximas.
 *
 * `revision` impede que dois administradores salvem um por cima do outro.
 */
class FichaFormularioController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('Cadastro/Formulario', [
            'config'       => ['campos' => FormularioFicha::comDadosDaEmpresa(FormularioFicha::atual()['campos'])] + FormularioFicha::atual(),
            'camposPadrao' => array_values(FormularioFicha::fixos()),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $revisao = filter_var($request->input('revision'), FILTER_VALIDATE_INT);
        if ($revisao === false || $revisao < 1) {
            return response()->json(['error' => 'Revisão inválida.'], 422);
        }

        try {
            $config = FormularioFicha::validar($request->all());
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $salvo = DB::transaction(function () use ($revisao, $config, $request) {
            $linha = FichaFormulario::query()->orderBy('id')->lockForUpdate()->first();
            $atual = $linha?->revision ?? 1;

            if ($atual !== $revisao) {
                return null;
            }

            $dados = ['revision' => $revisao + 1, 'config' => $config, 'alterado_por' => $request->user()->id];
            $linha ? $linha->update($dados) : FichaFormulario::create($dados);

            return true;
        });

        if (! $salvo) {
            return response()->json(['error' => 'O formulário foi alterado por outra pessoa. Atualize antes de salvar.'], 409);
        }

        $atual = FormularioFicha::atual();

        return response()->json(['campos' => FormularioFicha::comDadosDaEmpresa($atual['campos'])] + $atual);
    }
}
