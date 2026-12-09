<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Rotas;
use Tests\TestCase;

/**
 * Trava do 09/12: nenhuma tela pode responder com cabeçalho grande.
 *
 * O nginx lê o cabeçalho que vem do PHP-FPM num buffer de 4 KB por padrão
 * (fastcgi_buffer_size). Passou disso, ele não entrega a página: responde 502
 * e loga "upstream sent too big header". Foi o que derrubou o site quando os
 * PRs #1 a #10 entraram — a tela de Notas passou de 4 KB por causa do
 * cabeçalho `Link` de pré-carregamento.
 *
 * Em produção cada cabeçalho cresce um pouco (o domínio inteiro em URLs, o
 * HSTS, cookies maiores), por isso o teto aqui é 3 KB, não 4: sobra 1 KB de
 * folga. A VM tem buffer de 64 KB desde aquele dia, mas uma VM nova não terá.
 */
class TamanhoDoCabecalhoTest extends TestCase
{
    use RefreshDatabase;

    private const TETO_EM_BYTES = 3072;

    public function test_nenhuma_tela_responde_com_cabecalho_acima_do_teto(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $telas = collect(Rotas::getRoutes()->getRoutes())
            ->filter(fn (Route $r) => in_array('GET', $r->methods(), true))
            ->filter(fn (Route $r) => in_array('auth', $r->gatherMiddleware(), true))
            ->filter(fn (Route $r) => $r->parameterNames() === [])
            ->map(fn (Route $r) => '/' . ltrim($r->uri(), '/'))
            ->unique()
            ->values();

        $this->assertNotEmpty($telas, 'Nenhuma tela encontrada para medir.');

        $medidas = [];

        foreach ($telas as $url) {
            $resposta = $this->actingAs($admin)->get($url);

            // Só interessa o que chega a virar página; redirect e erro de
            // permissão têm cabeçalho pequeno e outros testes cuidam deles.
            if ($resposta->status() !== 200) {
                continue;
            }

            $medidas[$url] = strlen((string) $resposta->baseResponse->headers);
        }

        $this->assertNotEmpty($medidas, 'Nenhuma tela respondeu 200 para o admin.');

        $estouradas = array_filter($medidas, fn (int $bytes) => $bytes > self::TETO_EM_BYTES);
        arsort($estouradas);

        $this->assertSame([], $estouradas, sprintf(
            "Cabeçalho acima de %d bytes (o nginx corta em 4 KB e o site cai com 502):\n%s",
            self::TETO_EM_BYTES,
            collect($estouradas)->map(fn ($b, $u) => "  {$u}: {$b} bytes")->join("\n"),
        ));
    }
}
