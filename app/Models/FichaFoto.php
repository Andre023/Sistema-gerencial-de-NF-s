<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Foto que o fornecedor mandou junto com a ficha (até duas, já reduzidas no
 * navegador para WebP).
 *
 * O arquivo mora no disco 'privado', fora de public/, e só sai por uma rota
 * com login. Enquanto a ficha está em aberto a foto não expira; resolvida a
 * ficha (cadastrada ou rejeitada), começam os 14 dias até ela sair do disco
 * (`prazo_desde` e o comando cadastro:limpar-fotos).
 */
class FichaFoto extends Model
{
    protected $table = 'ficha_fotos';

    public const DISCO = 'privado';
    public const DIAS_DE_VALIDADE = 14;

    protected $fillable = ['ficha_id', 'ordem', 'mime', 'tamanho', 'caminho', 'prazo_desde'];

    protected $casts = [
        'ordem'       => 'integer',
        'tamanho'     => 'integer',
        'prazo_desde' => 'datetime',
    ];

    public function ficha(): BelongsTo
    {
        return $this->belongsTo(FichaCadastro::class, 'ficha_id');
    }

    /**
     * Grava o arquivo da foto. As pastas nascem com a umask do processo
     * (0700/0750): a do site (www-data) não deixaria o agendador nem a
     * importação (ubuntu, do grupo www-data) apagar ou gravar ali. Por isso
     * quem cria a pasta já a abre para o grupo (2770: o "2" mantém o grupo
     * www-data nas pastas de baixo). O chmod só vale para o dono da pasta;
     * nas dos outros ele falha calado, e tudo bem.
     */
    public static function gravarArquivo(string $caminho, string $conteudo): bool
    {
        $disco = Storage::disk(self::DISCO);
        if (! $disco->put($caminho, $conteudo)) {
            return false;
        }

        for ($pasta = dirname($caminho); $pasta !== '.' && $pasta !== '' && $pasta !== '/'; $pasta = dirname($pasta)) {
            @chmod($disco->path($pasta), 02770);
        }

        return true;
    }

    /**
     * Apaga o arquivo e a linha (arquivo que já não existe não é erro). Se o
     * arquivo não sair do disco (permissão,
     * disco cheio), a linha fica: assim a foto continua contando no espaço e
     * a limpeza tenta de novo amanhã, em vez de deixar um arquivo órfão.
     */
    public function apagarComArquivo(): bool
    {
        $disco = Storage::disk(self::DISCO);
        if (! $disco->delete($this->caminho) && $disco->exists($this->caminho)) {
            return false;
        }
        $this->delete();

        return true;
    }
}
