<?php

namespace App\Support\Cadastro;

use App\Models\FichaCadastro;
use App\Models\FichaFoto;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * As fotos das fichas. Veio do Hiper Compras (fichaFotos.js e fichaFotoPrazo.js).
 *
 *   • até 2 fotos por ficha, já reduzidas no navegador (WebP, ~360 KB);
 *   • o conteúdo real é conferido (assinatura do arquivo), não só o nome;
 *   • ficha em aberto: a foto fica guardada pelo tempo que for;
 *   • ficha resolvida: 14 dias, e o comando cadastro:limpar-fotos apaga;
 *   • teto de espaço (config cadastro.fotos_limite_mb): quando uma ficha nova
 *     não cabe, saem antes da hora as fotos das fichas resolvidas há mais
 *     tempo. Fotos de ficha em aberto nunca saem; se só elas ocupam o espaço,
 *     a ficha nova entra sem fotos e a equipe vê o aviso (fotos_sem_espaco).
 */
final class FotosDaFicha
{
    public const MAX_FOTOS = 2;
    public const MAX_BYTES_POR_FOTO = 400 * 1024;
    public const BYTES_ESTIMADOS_POR_FOTO = 360 * 1024;

    /**
     * Confere os arquivos enviados.
     *
     * @param  array<int, UploadedFile>  $arquivos
     * @return array{0: array<int, array{conteudo: string, mime: string}>, 1: string} [fotos, erro]
     */
    public static function ler(array $arquivos): array
    {
        $arquivos = array_values(array_filter($arquivos));

        if ($arquivos === []) {
            return [[], ''];
        }
        if (count($arquivos) > self::MAX_FOTOS) {
            return [[], 'Envie no máximo ' . self::MAX_FOTOS . ' fotos.'];
        }

        $fotos = [];
        foreach ($arquivos as $arquivo) {
            if (! $arquivo instanceof UploadedFile || ! $arquivo->isValid()) {
                return [[], 'Fotos inválidas.'];
            }
            if ($arquivo->getSize() > self::MAX_BYTES_POR_FOTO) {
                return [[], 'Foto grande demais. Use uma imagem menor.'];
            }

            $conteudo = (string) file_get_contents($arquivo->getRealPath());
            $mime = self::tipoReal($conteudo);

            if ($mime === null) {
                return [[], 'Uma das fotos não é uma imagem válida. Use fotos em formato WebP ou JPEG.'];
            }
            $fotos[] = ['conteudo' => $conteudo, 'mime' => $mime];
        }

        return [$fotos, ''];
    }

    /** O formato pelo conteúdo: só JPEG e WebP inteiros passam. */
    public static function tipoReal(string $dados): ?string
    {
        $n = strlen($dados);

        if ($n > 4 && $dados[0] === "\xFF" && $dados[1] === "\xD8" && $dados[2] === "\xFF"
            && $dados[$n - 2] === "\xFF" && $dados[$n - 1] === "\xD9") {
            return 'image/jpeg';
        }

        if ($n >= 20 && substr($dados, 0, 4) === 'RIFF' && substr($dados, 8, 4) === 'WEBP'
            && unpack('V', substr($dados, 4, 4))[1] === $n - 8
            && in_array(substr($dados, 12, 4), ['VP8 ', 'VP8L', 'VP8X'], true)) {
            return 'image/webp';
        }

        return null;
    }

    public static function limiteBytes(): int
    {
        $mb = (int) config('cadastro.fotos_limite_mb', 150);

        return ($mb > 0 ? $mb : 150) * 1024 * 1024;
    }

    /** Quanto as fotos ocupam hoje (as que ainda estão no disco). */
    public static function uso(?CarbonInterface $agora = null, bool $comContagem = false): array
    {
        $agora ??= now();
        $desde = $agora->copy()->subDays(FichaFoto::DIAS_DE_VALIDADE);
        $estimado = self::BYTES_ESTIMADOS_POR_FOTO;

        $linha = FichaCadastro::query()
            ->where('qtd_fotos', '>', 0)
            ->where(fn($q) => $q->whereIn('status', FichaCadastro::ABERTAS)
                ->orWhere(fn($r) => $r->whereIn('status', FichaCadastro::RESOLVIDAS)->where('tratado_em', '>=', $desde)))
            ->selectRaw("COALESCE(SUM(COALESCE(bytes_fotos, qtd_fotos * {$estimado})), 0) as bytes")
            ->selectRaw("COALESCE(SUM(CASE WHEN status IN ('pendente','espera') THEN 1 ELSE 0 END), 0) as abertas")
            ->selectRaw("MIN(CASE WHEN status = 'espera' THEN COALESCE(tratado_em, created_at) END) as espera_desde")
            ->first();

        $esperaDesde = $linha?->espera_desde ? \Carbon\Carbon::parse($linha->espera_desde) : null;

        return [
            'bytes'                 => (int) ($linha->bytes ?? 0),
            'limiteBytes'           => self::limiteBytes(),
            'fichasAbertasComFotos' => (int) ($linha->abertas ?? 0),
            'fichasSemEspaco'       => $comContagem
                ? FichaCadastro::abertas()->where('fotos_sem_espaco', '>', 0)->count()
                : null,
            'esperaMaisAntigaDesde' => $esperaDesde?->toIso8601String(),
            'esperaMaisAntigaDias'  => $esperaDesde ? max(0, (int) floor($esperaDesde->diffInDays($agora))) : null,
            'prazoDias'             => FichaFoto::DIAS_DE_VALIDADE,
        ];
    }

    /**
     * Abre espaço para `bytesNovos`, apagando antes da hora as fotos das
     * fichas resolvidas há mais tempo. Devolve se coube.
     */
    public static function abrirEspaco(int $bytesNovos, ?CarbonInterface $agora = null): bool
    {
        $agora ??= now();
        $uso = self::uso($agora);
        $falta = $uso['bytes'] + $bytesNovos - $uso['limiteBytes'];

        if ($falta <= 0) {
            return true;
        }

        $candidatas = FichaCadastro::query()
            ->whereIn('status', FichaCadastro::RESOLVIDAS)
            ->where('qtd_fotos', '>', 0)
            ->where('tratado_em', '>=', $agora->copy()->subDays(FichaFoto::DIAS_DE_VALIDADE))
            ->where(fn($q) => $q->whereNull('bytes_fotos')->orWhere('bytes_fotos', '<>', 0))
            ->orderBy('tratado_em')
            ->limit(50)
            ->get(['id', 'qtd_fotos', 'bytes_fotos']);

        $liberar = [];
        foreach ($candidatas as $ficha) {
            if ($falta <= 0) {
                break;
            }
            $liberar[] = $ficha->id;
            $falta -= $ficha->bytes_fotos ?? $ficha->qtd_fotos * self::BYTES_ESTIMADOS_POR_FOTO;
        }

        if ($liberar !== []) {
            FichaFoto::query()->whereIn('ficha_id', $liberar)->get()->each->apagarComArquivo();
            FichaCadastro::query()->whereIn('id', $liberar)->update(['bytes_fotos' => 0]);
            Log::warning('Espaço das fotos das fichas: ' . count($liberar) . ' ficha(s) resolvida(s) tiveram as fotos apagadas antes do prazo.');
        }

        return $falta <= 0;
    }

    /** Grava as fotos de uma ficha recém-criada (disco 'privado' + linhas). */
    public static function gravar(FichaCadastro $ficha, array $fotos): void
    {
        foreach ($fotos as $ordem => $foto) {
            $extensao = $foto['mime'] === 'image/webp' ? 'webp' : 'jpg';
            $caminho = "fichas/{$ficha->id}/" . Str::uuid() . ".{$extensao}";

            // Sem o arquivo no disco, não há foto: a linha não é criada.
            if (! FichaFoto::gravarArquivo($caminho, $foto['conteudo'])) {
                report(new \RuntimeException("Não foi possível gravar a foto da ficha {$ficha->id} em {$caminho}."));
                continue;
            }

            FichaFoto::create([
                'ficha_id' => $ficha->id,
                'ordem'    => $ordem,
                'mime'     => $foto['mime'],
                'tamanho'  => strlen($foto['conteudo']),
                'caminho'  => $caminho,
            ]);
        }
    }

    /** Ficha voltou a ficar em aberto: as fotos param de contar prazo. */
    public static function pararPrazo(FichaCadastro $ficha): void
    {
        FichaFoto::query()->where('ficha_id', $ficha->id)->whereNotNull('prazo_desde')->update(['prazo_desde' => null]);
    }

    /** Ficha resolvida: começam os 14 dias das fotos. */
    public static function iniciarPrazo(FichaCadastro $ficha, CarbonInterface $desde): void
    {
        FichaFoto::query()->where('ficha_id', $ficha->id)->update(['prazo_desde' => $desde]);
    }

    /** Fotos cujo prazo acabou (usado pelo comando de limpeza). */
    public static function vencidas(?CarbonInterface $agora = null)
    {
        $agora ??= now();

        return FichaFoto::query()
            ->whereNotNull('prazo_desde')
            ->where('prazo_desde', '<=', $agora->copy()->subDays(FichaFoto::DIAS_DE_VALIDADE));
    }

    /** Recalcula o total gravado na ficha depois de apagar fotos dela. */
    public static function recontar(int $fichaId): void
    {
        DB::table('fichas_cadastro')->where('id', $fichaId)->update([
            'bytes_fotos' => (int) FichaFoto::query()->where('ficha_id', $fichaId)->sum('tamanho'),
        ]);
    }
}
