<?php

namespace App\Support\Cadastro;

use App\Models\FichaCadastro;
use App\Models\User;
use App\Models\UsuarioAcesso;
use Illuminate\Support\Collection;

/**
 * O comprador de cada ficha. Veio do Hiper Compras (fichaGestor.js).
 *
 * Na ficha pública, os campos de comprador (o "Gestor de Categorias" e
 * qualquer campo personalizado cujo nome fale em comprador ou gestor) viram
 * uma lista com as contas de comprador do Cadastro: o fornecedor escolhe, não
 * digita. A ficha guarda quem foi escolhido (`responsavel_id`), e é esse
 * comprador que vê a ficha nas pendentes e dá o parecer.
 *
 * Fichas antigas, com o nome digitado à mão, ainda são reconhecidas pela
 * semelhança do nome com o da conta.
 */
final class CompradoresDaFicha
{
    public static function ehCampoComprador(array $campo): bool
    {
        $id = (string) ($campo['id'] ?? '');

        return $id === 'gestor'
            || (str_starts_with($id, 'extra_') && (bool) preg_match('/\b(COMPRADOR|COMPRADORES|GESTOR)\b/', Texto::nome($campo['label'] ?? '')));
    }

    /** O nome digitado bate com o da conta? ("Ana" bate com "ANA PAULA"; menos de 3 letras não conta.) */
    public static function corresponde(?string $digitado, ?string $nomeConta): bool
    {
        $a = Texto::nome($digitado);
        $b = Texto::nome($nomeConta);

        if (mb_strlen($a) < 3 || $b === '') {
            return false;
        }

        return $a === $b || str_contains(" {$b} ", " {$a} ") || str_contains(" {$a} ", " {$b} ");
    }

    /** Os nomes de comprador escritos na ficha (gestor e campos personalizados de comprador). */
    public static function indicados(FichaCadastro|array $ficha): array
    {
        $gestor = is_array($ficha) ? ($ficha['gestor'] ?? '') : $ficha->gestor;
        $extras = is_array($ficha) ? ($ficha['extras'] ?? []) : ($ficha->extras ?? []);
        $snapshot = is_array($ficha) ? ($ficha['campos_snapshot'] ?? []) : ($ficha->campos_snapshot ?? []);

        $nomes = [$gestor];
        foreach ($snapshot ?? [] as $campo) {
            if (($campo['id'] ?? '') !== 'gestor' && self::ehCampoComprador($campo)) {
                $nomes[] = $extras[$campo['id']] ?? '';
            }
        }

        return array_values(array_filter($nomes, fn($n) => is_string($n) && trim($n) !== ''));
    }

    public static function fichaIndica(FichaCadastro|array $ficha, ?string $nomeConta): bool
    {
        foreach (self::indicados($ficha) as $nome) {
            if (self::corresponde($nome, $nomeConta)) {
                return true;
            }
        }

        return false;
    }

    /** Na ficha pública os campos de comprador viram lista com os compradores cadastrados. */
    public static function comOpcoes(array $campos, array $nomes): array
    {
        if ($nomes === []) {
            return $campos;
        }

        return array_map(fn(array $campo) => self::ehCampoComprador($campo)
            ? ['type' => 'select', 'options' => $nomes] + $campo
            : $campo, $campos);
    }

    /** A conta escolhida pelo fornecedor, ou null. */
    public static function escolhido(array $campos, array $data, array $extras, Collection $compradores): ?User
    {
        foreach ($campos as $campo) {
            if (! self::ehCampoComprador($campo)) {
                continue;
            }
            $valor = $campo['id'] === 'gestor' ? ($data['gestor'] ?? '') : ($extras[$campo['id']] ?? '');
            if ($valor !== '' && ($conta = $compradores->firstWhere('name', $valor))) {
                return $conta;
            }
        }

        return null;
    }

    /** Com lista de compradores, só vale um nome da lista. */
    public static function erros(array $campos, array $data, array $extras, array $nomes): array
    {
        if ($nomes === []) {
            return [];
        }

        $erros = [];
        foreach ($campos as $campo) {
            if (! self::ehCampoComprador($campo)) {
                continue;
            }
            $valor = $campo['id'] === 'gestor' ? ($data['gestor'] ?? '') : ($extras[$campo['id']] ?? '');
            if ($valor !== '' && ! in_array($valor, $nomes, true)) {
                $erros[$campo['id']] = 'Selecione um comprador da lista.';
            }
        }

        return $erros;
    }

    /**
     * As contas de comprador do Cadastro, em ordem de nome: é a lista que o
     * fornecedor vê e a que recebe as fichas. Comprador é quem tem a função
     * "comprador" e o Cadastro aberto pelo perfil de acesso.
     *
     * @return Collection<int, User>
     */
    public static function cadastrados(): Collection
    {
        return User::query()
            ->where('role', '!=', User::ROLE_SISTEMA)
            ->whereIn('id', UsuarioAcesso::query()
                ->where('perfil_cadastro', UsuarioAcesso::PERFIL_COMPRADOR)
                ->select('user_id'))
            ->with(['acesso', 'perfisDeAcesso'])
            ->orderBy('name')
            ->get(['id', 'name', 'role'])
            ->filter(fn (User $u) => $u->ehCompradorDoCadastro())
            ->map(fn (User $u) => $u->setVisible(['id', 'name']))
            ->values();
    }
}
