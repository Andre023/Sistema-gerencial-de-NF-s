<?php

namespace App\Support\Solicitacoes;

use App\Models\SolicitacaoPessoa;
use App\Models\SolicitacaoPessoaConta;
use App\Models\User;
use App\Support\Cadastro\Texto;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * As contas do sistema na lista de pessoas dos setores.
 *
 *   • parecidas(): enquanto o nome é digitado, as contas com nome parecido,
 *     para ligar a pessoa à conta dela. Só aparecem contas que ainda não
 *     estão em setor nenhum: uma conta fica em UM setor só.
 *   • vincular() / desvincular(): liga e solta. Só quem está na lista tem
 *     conta: quem sai solta a conta (ver SolicitacaoPessoa::booted), que pode
 *     então entrar em outro setor.
 *
 * A trava "uma conta, um setor" também está no banco (user_id único em
 * solicitacao_pessoa_contas): duas telas ligando a mesma conta no mesmo
 * instante não passam as duas.
 */
class ContasDasPessoas
{
    private const LIMITE = 6;

    /** Palavras que não ajudam a achar ninguém ("Maria DA Silva"). */
    private const LIGACOES = ['da', 'das', 'de', 'do', 'dos', 'e'];

    /**
     * As contas livres com nome parecido, das mais parecidas para as menos.
     *
     * @return list<array{id: int, nome: string, email: string}>
     */
    public static function parecidas(string $nome): array
    {
        $procuradas = self::palavras(Texto::chave($nome));
        if ($procuradas === []) {
            return [];
        }

        return self::livres()
            ->map(function (User $conta) use ($procuradas) {
                $chave = Texto::chave($conta->name);

                return ['conta' => $conta, 'ordem' => $chave, 'pontos' => self::pontos($procuradas, self::palavras($chave))];
            })
            ->filter(fn (array $x) => $x['pontos'] > 0)
            ->sortBy([['pontos', 'desc'], ['ordem', 'asc']])
            ->take(self::LIMITE)
            ->map(fn (array $x) => self::dados($x['conta']))
            ->values()
            ->all();
    }

    /**
     * Liga a pessoa à conta. Quem está fora da lista não tem conta, e conta que
     * já está em outro setor (ou com outra pessoa deste) não passa. Chamar dentro
     * de uma transação quando a pessoa acabou de ser criada, para ela não ficar
     * na lista sem a conta pedida.
     */
    public static function vincular(SolicitacaoPessoa $pessoa, int $userId): void
    {
        if (! $pessoa->ativo) {
            throw ValidationException::withMessages(['user_id' => 'Volte a pessoa para a lista antes de ligar a conta.']);
        }

        $conta = User::where('role', '!=', User::ROLE_SISTEMA)->find($userId);
        if (! $conta) {
            throw ValidationException::withMessages(['user_id' => 'Essa conta não existe mais. Escolha outra.']);
        }

        $ocupada = SolicitacaoPessoaConta::with('pessoa.setor')->where('user_id', $conta->id)->first();
        if ($ocupada && $ocupada->pessoa_id !== $pessoa->id) {
            throw ValidationException::withMessages(['user_id' => self::ondeEsta($conta, $ocupada, $pessoa)]);
        }

        try {
            SolicitacaoPessoaConta::updateOrCreate(['pessoa_id' => $pessoa->id], ['user_id' => $conta->id]);
        } catch (UniqueConstraintViolationException) {
            // A chave única do banco segurou: outra tela ligou a mesma conta agora há pouco.
            throw ValidationException::withMessages(['user_id' => "A conta de {$conta->name} acabou de entrar em outro setor."]);
        }
    }

    public static function desvincular(SolicitacaoPessoa $pessoa): void
    {
        $pessoa->vinculo()->delete();
    }

    /** O que a tela mostra de uma conta: o nome e o e-mail só em parte. */
    public static function dados(User $conta): array
    {
        return ['id' => $conta->id, 'nome' => $conta->name, 'email' => self::emailEmParte((string) $conta->email)];
    }

    /** "mariana.souza@hiper.com" → "ma•••@hiper.com": dá para distinguir duas Marianas sem expor o e-mail. */
    private static function emailEmParte(string $email): string
    {
        [$nome, $dominio] = array_pad(explode('@', $email, 2), 2, '');

        return $dominio === '' ? '•••' : mb_substr($nome, 0, 2) . '•••@' . $dominio;
    }

    /** Contas de gente (não a do Hipermon) que ainda não estão em setor nenhum. */
    private static function livres(): Collection
    {
        return User::query()
            ->where('role', '!=', User::ROLE_SISTEMA)
            ->whereNotIn('id', SolicitacaoPessoaConta::query()->whereNotNull('user_id')->select('user_id'))
            ->get(['id', 'name', 'email']);
    }

    private static function ondeEsta(User $conta, SolicitacaoPessoaConta $ocupada, SolicitacaoPessoa $pessoa): string
    {
        $outra = $ocupada->pessoa;

        return (int) $outra->setor_id === (int) $pessoa->setor_id
            ? "A conta de {$conta->name} já está na lista deste setor, com {$outra->nome}."
            : "A conta de {$conta->name} já está no setor {$outra->setor->nome}. Uma conta fica em um setor só.";
    }

    /**
     * Quanto as palavras da conta lembram as digitadas: palavra igual vale 3,
     * começo de palavra (ainda digitando) vale 2, uma letra trocada, faltando ou
     * sobrando vale 1 ("Luis" e "Luiz", "Mariana" e "Marianna").
     */
    private static function pontos(array $procuradas, array $daConta): int
    {
        $total = 0;
        foreach ($procuradas as $p) {
            $melhor = 0;
            foreach ($daConta as $c) {
                $melhor = max($melhor, match (true) {
                    $c === $p                   => 3,
                    str_starts_with($c, $p)     => 2,
                    strlen($p) >= 4 && (levenshtein($p, $c) <= 1 || levenshtein($p, substr($c, 0, strlen($p))) <= 1) => 1,
                    default                     => 0,
                });
            }
            $total += $melhor;
        }

        return $total;
    }

    /**
     * As palavras que contam de um nome já passado por Texto::chave (sem acento,
     * minúsculo, um espaço entre as palavras).
     *
     * @return list<string>
     */
    private static function palavras(string $chave): array
    {
        $palavras = array_filter(
            explode(' ', $chave),
            fn (string $p) => strlen($p) >= 2 && ! in_array($p, self::LIGACOES, true),
        );

        return array_values(array_unique($palavras));
    }
}
