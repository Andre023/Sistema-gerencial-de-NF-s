#!/usr/bin/env bash
#
# Compila os assets AQUI (na sua máquina) e envia o resultado para a VM.
#
# Por que não compilar no servidor: a VM é uma Always Free de 1 GB de RAM. O
# `vite build` é a etapa mais pesada de todo o processo, e um pico de memória lá
# não trava só o build — o OOM killer do Linux escolhe a vítima pelo consumo, e
# os maiores candidatos são justamente o MySQL e o php-fpm. Ou seja: um build
# apertado pode derrubar o site que ele deveria atualizar.
#
# Compilando na máquina de desenvolvimento, a VM só recebe arquivo pronto — e
# nem precisa ter Node instalado.
#
# Uso (a partir da raiz do projeto, no Git Bash):
#     bash scripts/enviar-assets.sh
#
# Configuração por variável de ambiente (com padrões para esta instalação):
#     NFS_SSH_HOST=ubuntu@163.176.154.52
#     NFS_SSH_KEY="/c/keys/sistema gerencial nf/ssh-key-2026-09-16.key"
#
set -euo pipefail

SSH_HOST="${NFS_SSH_HOST:-ubuntu@163.176.154.52}"
SSH_KEY="${NFS_SSH_KEY:-/c/keys/sistema gerencial nf/ssh-key-2026-09-16.key}"
DESTINO="/var/www/nfs/public/"

cd "$(dirname "$0")/.."

# ─── 1. Build ─────────────────────────────────────────────────────────────────

echo "→ Compilando os assets..."
npm run build

if [[ ! -f public/build/manifest.json ]]; then
    echo "✗ O build não gerou public/build/manifest.json. Nada foi enviado." >&2
    exit 1
fi

echo "✓ Build pronto ($(du -sh public/build | cut -f1))"

# ─── 1b. O bundle aponta para o Reverb de produção? ───────────────────────────
#
# O `vite build` grava DENTRO do bundle o endereço do WebSocket (VITE_REVERB_*).
# Ele lê o `.env.production` por cima do `.env` — e se o `.env.production` não
# existir nesta máquina, o que vai para o ar é o `.env` de desenvolvimento, com
# o Reverb em localhost. Foi o que aconteceu em 17/09/2026: o site subiu, o PHP
# estava certo, e mesmo assim ninguém aparecia online, o sino não atualizava e
# o chat não chegava, porque cada navegador tentava abrir o WebSocket na
# própria máquina. Só apareceu quando a equipe reclamou.
#
# Por isso o envio é recusado se o host de produção não estiver no bundle.

HOST_PRODUCAO="${NFS_REVERB_HOST:-hipermon-nfs.duckdns.org}"
BUNDLE_APP=$(ls public/build/assets/app-*.js 2>/dev/null | head -1)

if [[ -z "${BUNDLE_APP}" ]] || ! grep -q "wsHost:\"${HOST_PRODUCAO}\"" "${BUNDLE_APP}"; then
    echo "✗ O bundle NÃO aponta para o Reverb de produção (${HOST_PRODUCAO})." >&2
    echo "  Encontrado: $(grep -o 'wsHost:"[^"]*"' "${BUNDLE_APP:-/dev/null}" | head -1 || echo 'nada')" >&2
    echo "  Crie .env.production na raiz do projeto com os VITE_REVERB_* de produção" >&2
    echo "  (ver .env.production.example) e rode de novo. Nada foi enviado." >&2
    exit 1
fi

echo "✓ Bundle aponta para ${HOST_PRODUCAO}"

# ─── 1c. Nenhum arquivo .mjs no build ─────────────────────────────────────────
#
# O nginx da VM entrega .mjs como application/octet-stream, e o navegador se
# recusa a rodar módulo que não venha como JavaScript. Em 11/12/2026 o leitor
# de PDF da importação da DANFE (pdf.worker.min.mjs) quebrou no ar assim, sem
# nenhum erro aqui. O vite.config.js renomeia esses arquivos para .js; se um
# .mjs aparecer de novo, o envio para antes de chegar ao site.

ARQUIVOS_MJS=$(find public/build -name '*.mjs' 2>/dev/null)
if [[ -n "${ARQUIVOS_MJS}" ]]; then
    echo "✗ O build gerou arquivo .mjs, que o nginx da produção entrega com o tipo errado:" >&2
    echo "${ARQUIVOS_MJS}" | sed 's/^/    /' >&2
    echo "  Ajuste o assetFileNames do vite.config.js para sair como .js. Nada foi enviado." >&2
    exit 1
fi

echo "✓ Nenhum arquivo .mjs no build"

# ─── 2. Envio ─────────────────────────────────────────────────────────────────

OPCOES_SSH=()
if [[ -n "${SSH_KEY}" ]]; then
    if [[ ! -f "${SSH_KEY}" ]]; then
        echo "✗ Chave não encontrada em: ${SSH_KEY}" >&2
        echo "  Ajuste com: export NFS_SSH_KEY=/caminho/da/chave" >&2
        exit 1
    fi
    OPCOES_SSH=(-i "${SSH_KEY}")
fi

# Os programas podem ser trocados por variável: no Windows, o ssh/scp que lê o
# agente de chaves do Windows é o de C:\Windows\System32\OpenSSH, não o do Git Bash.
SSH_BIN="${NFS_SSH:-ssh}"
SCP_BIN="${NFS_SCP:-scp}"

# Envio em duas etapas, e não direto em public/build:
#
# Em 09/12/2026 o scp do Windows recriou public/build com permissão 700 (só o
# dono lê). O PHP roda como www-data, não achou o manifest.json e TODA página
# deu erro 500 até alguém corrigir a permissão na mão.
#
# Por isso: (a) o scp entrega numa pasta temporária do servidor, longe do site;
# (b) lá as permissões são abertas para leitura; (c) só então os arquivos entram
# em public/build — primeiro os assets, por último o manifest.json, trocado de
# uma vez (mv), para nenhuma página ler um manifest pela metade ou apontando
# para um arquivo que ainda não chegou.
#
# Os nomes têm hash, então arquivo novo nunca sobrescreve o antigo: quem estiver
# com a página velha aberta continua achando os pedaços dela até recarregar.
echo "→ Enviando para ${SSH_HOST} (pasta temporária, fora do site)..."
TEMP_REMOTO="$("${SSH_BIN}" "${OPCOES_SSH[@]}" "${SSH_HOST}" 'mktemp -d /tmp/nfs-build-XXXXXX' | tr -d '\r')"
if [[ "${TEMP_REMOTO}" != /tmp/nfs-build-* ]]; then
    echo "✗ Não consegui criar a pasta temporária no servidor (veio: '${TEMP_REMOTO}')." >&2
    echo "  Nada foi trocado no site." >&2
    exit 1
fi

"${SCP_BIN}" "${OPCOES_SSH[@]}" -r public/build "${SSH_HOST}:${TEMP_REMOTO}/"

echo "→ Colocando no site (permissão de leitura antes, manifest por último)..."
"${SSH_BIN}" "${OPCOES_SSH[@]}" "${SSH_HOST}" bash -s -- "${TEMP_REMOTO}" "${DESTINO}build" <<'NO_SERVIDOR'
set -euo pipefail
NOVO="$1/build"
SITE="$2"

if [[ ! -f "${NOVO}/manifest.json" ]]; then
    echo "✗ O envio não chegou inteiro (falta manifest.json). Nada foi trocado no site." >&2
    rm -rf "$1"
    exit 1
fi

# Leitura para todos (o www-data precisa ler); pastas com o x para poder entrar.
chmod -R a+rX "${NOVO}"

mkdir -p "${SITE}/assets"
cp -R "${NOVO}/assets/." "${SITE}/assets/"
cp "${NOVO}/manifest.json" "${SITE}/manifest.json.novo"
mv -f "${SITE}/manifest.json.novo" "${SITE}/manifest.json"

rm -rf "$1"

# A pasta do site também (o incidente de 09/12 foi justamente nela). Se algum
# arquivo antigo não deixar, quem decide é a prova logo abaixo.
chmod -R a+rX "${SITE}" || true

# Prova: as pastas e o manifest estão abertos para leitura de qualquer usuário.
if [[ "$(stat -c '%A' "${SITE}" | cut -c8-10)" != r-x ]] \
    || [[ "$(stat -c '%A' "${SITE}/assets" | cut -c8-10)" != r-x ]] \
    || [[ "$(stat -c '%A' "${SITE}/manifest.json" | cut -c8)" != r ]]; then
    echo "✗ public/build ou o manifest.json não ficaram legíveis para o www-data." >&2
    echo "  Corrija já: chmod -R a+rX ${SITE}" >&2
    exit 1
fi
echo "  public/build legível para o site (manifest e assets)."
NO_SERVIDOR

echo
echo "✓ Assets enviados."
echo
echo "Agora, no servidor:"
echo "    cd /var/www/nfs && git pull && bash scripts/deploy.sh"
echo
echo "Com o tempo, os assets antigos se acumulam em public/build/assets (nome com"
echo "hash, nada é sobrescrito). De vez em quando vale limpar a pasta na VM e"
echo "reenviar — mas só com o site parado ou fora do horário de uso, porque apaga"
echo "os pedaços de quem estiver com a página aberta."
