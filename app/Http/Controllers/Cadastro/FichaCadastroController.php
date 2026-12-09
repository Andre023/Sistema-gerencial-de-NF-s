<?php

namespace App\Http\Controllers\Cadastro;

use App\Http\Controllers\Controller;
use App\Models\FichaCadastro;
use App\Models\FichaComentario;
use App\Models\FichaFoto;
use App\Models\User;
use App\Support\Cadastro\CompradoresDaFicha;
use App\Support\Cadastro\FormularioFicha;
use App\Support\Cadastro\FotosDaFicha;
use App\Support\Cadastro\ValidacaoFicha;
use App\Support\Cadastro\VisibilidadeFicha;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as RespostaHttp;

/**
 * As fichas recebidas: a tela do Cadastro de produtos.
 *
 * Veio do Hiper Compras (fichaCadastroController.js), com as mesmas regras:
 *   • o comprador dá o parecer (pode / não cadastrar) e, nas fichas em
 *     aberto, vê só as dele (VisibilidadeFicha);
 *   • quem cadastra no ERP edita a ficha e muda a situação (pendente, em
 *     espera, cadastrada, rejeitada);
 *   • todos que veem a ficha comentam; só o autor (ou o admin) apaga;
 *   • só o admin exclui a ficha.
 *
 * A lista é JSON (a tela pede página a página e se atualiza sozinha a cada
 * 30 s); a página em si é Inertia.
 */
class FichaCadastroController extends Controller
{
    private const FILTRO_PARECER = ['pode', 'nao', 'sem'];

    public function index(Request $request): Response
    {
        return Inertia::render('Cadastro/Fichas', [
            'compradores' => CompradoresDaFicha::cadastrados()->map(fn(User $u) => ['id' => $u->id, 'nome' => $u->name])->values(),
            'linkPublico' => route('ficha-publica.mostrar'),
            'abaInicial'  => in_array($request->query('aba'), FichaCadastro::STATUS, true) ? $request->query('aba') : 'pendente',
            'camposPadrao' => FormularioFicha::camposPadraoSemCnpj(),
        ]);
    }

    public function lista(Request $request): JsonResponse
    {
        $user = $request->user();
        $status = in_array($request->query('status'), FichaCadastro::STATUS, true) ? $request->query('status') : '';
        $parecer = in_array($request->query('parecer'), self::FILTRO_PARECER, true) ? $request->query('parecer') : '';
        $busca = mb_substr(trim((string) $request->query('q', '')), 0, 80);

        $pagina = filter_var($request->query('page', 1), FILTER_VALIDATE_INT);
        $porPagina = filter_var($request->query('limit', 20), FILTER_VALIDATE_INT);
        if ($pagina === false || $pagina < 1 || $pagina > 10000 || $porPagina === false || $porPagina < 1) {
            return response()->json(['error' => 'Página ou limite inválido.'], 422);
        }
        $porPagina = min($porPagina, 100);

        $base = FichaCadastro::query();
        $this->aplicarBusca($base, $busca);
        VisibilidadeFicha::filtrar($base, $user);

        $filtrada = (clone $base)
            ->when($status !== '', fn(Builder $q) => $q->where('status', $status))
            ->when($parecer !== '', fn(Builder $q) => $this->aplicarParecer($q, $parecer));

        $total = (clone $filtrada)->count();

        $fichas = (clone $filtrada)
            ->with(['fotos:id,ficha_id,ordem', 'comentarios'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->forPage($pagina, $porPagina)
            ->get();

        $nomes = User::query()->whereIn('id', $fichas->pluck('responsavel_id')->filter()->unique())->pluck('name', 'id');

        $resposta = [
            'items'      => $fichas->map(fn(FichaCadastro $f) => $f->paraTela($nomes[$f->responsavel_id] ?? null))->values(),
            'page'       => $pagina,
            'limit'      => $porPagina,
            'total'      => $total,
            'totalPages' => (int) ceil($total / $porPagina),
            'resumo'     => $this->resumo($base, $status),
        ];

        // Fichas que chegaram depois que a pessoa abriu a tela (o selo "Nova").
        $desde = $request->query('novasDesde');
        if (is_string($desde) && strtotime($desde) !== false) {
            $resposta['novas'] = (clone $filtrada)
                ->where('created_at', '>', \Carbon\Carbon::parse($desde))
                ->when(VisibilidadeFicha::soAsProprias($user), fn(Builder $q) => $q->where('parecer', ''))
                ->count();
        }

        return response()->json($resposta);
    }

    /** Contador do menu: quantas fichas esperam esta pessoa. */
    public function pendentes(Request $request): JsonResponse
    {
        $user = $request->user();

        if (VisibilidadeFicha::soAsProprias($user)) {
            $minhas = FichaCadastro::query()
                ->where('status', 'pendente')
                ->where('parecer', '')
                ->where(fn(Builder $q) => $q->where('responsavel_id', $user->id)->orWhereNull('responsavel_id'))
                ->orderByDesc('created_at')
                ->limit(2000)
                ->get(['id', 'responsavel_id', 'gestor', 'extras', 'campos_snapshot', 'razao', 'created_at'])
                ->filter(fn(FichaCadastro $f) => $f->responsavel_id || CompradoresDaFicha::fichaIndica($f, $user->name))
                ->values();

            return response()->json([
                'pendentes'   => $minhas->count(),
                'ultimaEm'    => $minhas->first()?->created_at?->toIso8601String(),
                'ultimaRazao' => $minhas->first()?->razao ?? '',
            ]);
        }

        $ultima = FichaCadastro::where('status', 'pendente')->latest()->first(['created_at', 'razao']);

        return response()->json([
            'pendentes'   => FichaCadastro::where('status', 'pendente')->count(),
            'ultimaEm'    => $ultima?->created_at?->toIso8601String(),
            'ultimaRazao' => $ultima?->razao ?? '',
        ]);
    }

    public function compradores(): JsonResponse
    {
        return response()->json(CompradoresDaFicha::cadastrados()->map(fn(User $u) => ['id' => $u->id, 'nome' => $u->name])->values());
    }

    public function editar(Request $request, FichaCadastro $ficha): JsonResponse
    {
        Gate::authorize('tratar-ficha');

        $admin = $request->user()->isAdmin();
        $campos = $ficha->campos();
        $opcoesCompra = collect($campos)->firstWhere('id', 'compra')['options'] ?? FormularioFicha::OPCOES_COMPRA;

        [$dados, $erros] = ValidacaoFicha::validar($request->all(), $campos, $opcoesCompra, $admin, $ficha);

        // Na edição o campo de comprador é texto livre (a lista é só da ficha pública).
        $camposEdicao = array_map(fn(array $c) => $c['id'] !== 'gestor' && CompradoresDaFicha::ehCampoComprador($c)
            ? ['type' => 'text', 'options' => []] + $c
            : $c, $campos);
        [$extras, $errosExtras] = FormularioFicha::validarExtras($request->all(), $camposEdicao, $admin);
        $erros += $errosExtras;

        if ($erros) {
            return response()->json(['error' => 'Confira os campos destacados.', 'errors' => $erros], 422);
        }

        $ficha->fill($dados);
        $ficha->extras = $extras;

        $ids = array_column($campos, 'id');
        if (in_array('qtd', $ids, true) && ! array_key_exists('qtd', $dados)) {
            $ficha->qtd = null;
        }
        if (in_array('custo', $ids, true) && ! array_key_exists('custo', $dados)) {
            $ficha->custo = null;
        }

        // Corrigir o comprador na ficha muda também quem é avisado.
        if (collect($campos)->contains(fn($c) => CompradoresDaFicha::ehCampoComprador($c))) {
            $ficha->responsavel_id = CompradoresDaFicha::escolhido($campos, $dados, $extras, CompradoresDaFicha::cadastrados())?->id;
        }

        $ficha->save();

        return response()->json($this->paraTela($ficha));
    }

    public function status(Request $request, FichaCadastro $ficha): JsonResponse
    {
        Gate::authorize('tratar-ficha');

        $novo = $request->input('status');
        if (! in_array($novo, FichaCadastro::STATUS, true)) {
            return response()->json(['error' => 'Status inválido.'], 422);
        }

        $user = $request->user();
        $aberta = in_array($novo, FichaCadastro::ABERTAS, true);

        // Reabrir tira o prazo das fotos ANTES de mudar a situação: a foto
        // nunca conta prazo numa ficha aberta.
        if ($aberta) {
            FotosDaFicha::pararPrazo($ficha);
        }

        $ficha->status = $novo;
        if ($novo === 'pendente') {
            $ficha->tratado_por = null;
            $ficha->tratado_por_id = null;
            $ficha->tratado_em = null;
        } else {
            $ficha->tratado_por = $user->name;
            $ficha->tratado_por_id = $user->id;
            $ficha->tratado_em = now();
        }
        $ficha->save();

        if (! $aberta && $ficha->qtd_fotos > 0) {
            FotosDaFicha::iniciarPrazo($ficha, $ficha->tratado_em);
        }

        return response()->json($this->paraTela($ficha));
    }

    public function parecer(Request $request, FichaCadastro $ficha): JsonResponse
    {
        Gate::authorize('parecer-ficha');

        $parecer = (string) $request->input('parecer', '');
        if (! in_array($parecer, FichaCadastro::PARECERES, true)) {
            return response()->json(['error' => 'Parecer inválido.'], 422);
        }
        $this->exigirVisivel($request->user(), $ficha);

        $ficha->forceFill($parecer === ''
            ? ['parecer' => '', 'parecer_por' => null, 'parecer_em' => null]
            : ['parecer' => $parecer, 'parecer_por' => $request->user()->name, 'parecer_em' => now()])->save();

        return response()->json($this->paraTela($ficha));
    }

    public function excluir(FichaCadastro $ficha): JsonResponse
    {
        Gate::authorize('gerenciar-cadastro');

        $ficha->fotos->each->apagarComArquivo();
        $ficha->delete();

        return response()->json(['ok' => true]);
    }

    public function foto(Request $request, FichaFoto $foto): RespostaHttp
    {
        $this->exigirVisivel($request->user(), $foto->ficha);

        $disco = Storage::disk(FichaFoto::DISCO);
        if (! $disco->exists($foto->caminho)) {
            abort(404, 'Foto não encontrada. Ela pode ter sido apagada após o prazo.');
        }

        return $disco->response($foto->caminho, null, [
            'Content-Type'  => $foto->mime,
            'Cache-Control' => 'private, max-age=3600',
        ], 'inline');
    }

    public function comentar(Request $request, FichaCadastro $ficha): JsonResponse
    {
        $texto = trim((string) $request->input('texto', ''));
        if ($texto === '') {
            return response()->json(['error' => 'Escreva o comentário.'], 422);
        }
        if (mb_strlen($texto) > FichaComentario::TAMANHO) {
            return response()->json(['error' => 'O comentário pode ter até ' . FichaComentario::TAMANHO . ' caracteres.'], 422);
        }
        $this->exigirVisivel($request->user(), $ficha);

        if ($ficha->comentarios()->count() >= FichaComentario::LIMITE_POR_FICHA) {
            return response()->json(['error' => 'Esta ficha chegou ao limite de comentários.'], 409);
        }

        $ficha->comentarios()->create([
            'user_id' => $request->user()->id,
            'autor'   => $request->user()->name,
            'texto'   => $texto,
        ]);

        return response()->json(['comentarios' => $ficha->comentarios()->get()->map->paraTela()->values()], 201);
    }

    public function excluirComentario(Request $request, FichaCadastro $ficha, FichaComentario $comentario): JsonResponse
    {
        abort_unless($comentario->ficha_id === $ficha->id, 404);
        $this->exigirVisivel($request->user(), $ficha);

        $user = $request->user();
        if (! $user->isAdmin() && $comentario->user_id !== $user->id) {
            return response()->json(['error' => 'Só quem escreveu pode apagar o comentário.'], 403);
        }

        $comentario->delete();

        return response()->json(['comentarios' => $ficha->comentarios()->get()->map->paraTela()->values()]);
    }

    // ─── Apoio ───────────────────────────────────────────────────────────────

    private function exigirVisivel(User $user, ?FichaCadastro $ficha): void
    {
        abort_if(! $ficha || ! VisibilidadeFicha::visivel($user, $ficha), 404, 'Ficha não encontrada.');
    }

    private function paraTela(FichaCadastro $ficha): array
    {
        $ficha->load(['fotos:id,ficha_id,ordem', 'comentarios']);

        return $ficha->paraTela($ficha->responsavel_id ? User::whereKey($ficha->responsavel_id)->value('name') : null);
    }

    /** Busca sem acento (a colação do MySQL já ignora acento e caixa). */
    private function aplicarBusca(Builder $q, string $busca): void
    {
        if ($busca === '') {
            return;
        }

        $termo = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $busca) . '%';

        $q->where(function (Builder $w) use ($termo) {
            foreach (['razao', 'descricao', 'marca', 'ean', 'codforn', 'gestor', 'cnpj'] as $coluna) {
                $w->orWhere($coluna, 'like', $termo);
            }
            $w->orWhere('extras', 'like', $termo)
                ->orWhereIn('responsavel_id', User::query()->where('name', 'like', $termo)->select('id'));
        });
    }

    private function aplicarParecer(Builder $q, string $parecer): Builder
    {
        return $parecer === 'sem' ? $q->where('parecer', '') : $q->where('parecer', $parecer);
    }

    /** Contagens das abas em aberto e, nelas, por parecer do comprador. */
    private function resumo(Builder $base, string $status): array
    {
        $contar = fn(string $st, ?string $parecer = null) => (clone $base)
            ->where('status', $st)
            ->when($parecer, fn(Builder $q) => $this->aplicarParecer($q, $parecer))
            ->count();

        $resumo = ['abas' => ['pendente' => $contar('pendente'), 'espera' => $contar('espera')]];

        if (in_array($status, FichaCadastro::ABERTAS, true)) {
            $todas = $resumo['abas'][$status];
            $pode = $contar($status, 'pode');
            $nao = $contar($status, 'nao');
            $resumo['pareceres'] = ['todas' => $todas, 'pode' => $pode, 'nao' => $nao, 'sem' => max(0, $todas - $pode - $nao)];
        }

        return $resumo;
    }
}
