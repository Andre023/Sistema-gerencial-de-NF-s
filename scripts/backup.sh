#!/usr/bin/env bash
#
# Backup diário do banco, com cópia FORA da VM.
#
# O backup que mora no mesmo disco que ele protege não é backup: se a VM morre,
# some tudo junto. Aqui o dump é gravado localmente (restore rápido) e enviado
# para o Object Storage da Oracle (restore mesmo depois de perder a máquina).
#
# O envio usa um PAR — Pre-Authenticated Request, um link temporário que a Oracle
# gera para um bucket. Duas vantagens sobre instalar a CLI da OCI: não precisa de
# chave nem SDK na VM, e o PAR pode ser criado como SOMENTE ESCRITA — assim, quem
# invadir o servidor consegue no máximo mandar arquivo novo, nunca ler nem apagar
# os backups anteriores. Como criar está no DEPLOY.md, seção 9.
#
# Desde 12/2026 há um segundo destino, independente do primeiro: o Cloudflare R2
# (DEPLOY.md, seção 9.4). Os dois são opcionais; configurado um ou os dois, cada
# envio é conferido, e uma falha em qualquer um faz o script terminar com erro.
#
# Uso (via cron, ver DEPLOY.md):
#     bash /var/www/nfs/scripts/backup.sh
#
set -euo pipefail

# O dump é o sistema inteiro em texto: notas, e-mails, hashes de senha. Nascendo
# com a permissão padrão (644) qualquer usuário da máquina lê. O umask aqui faz
# TODO arquivo criado por este script sair 600 — inclusive os das próximas noites.
# (Ajustar a permissão só dos arquivos existentes não resolve: o script recria.)
umask 077

APP_DIR="/var/www/nfs"
BACKUP_DIR="/var/backups/nfs"
MANTER_DIAS=14
# Com segundos: dois backups no mesmo minuto (um deploy repetido logo em seguida)
# teriam o mesmo nome — aqui um apagaria o outro, e no R2 a trava do bucket
# recusaria o segundo envio. Quem procura backup usa nfs-*.sql.gz: serve igual.
CARIMBO="$(date +%F-%H%M%S)"

cd "${APP_DIR}"

le_env() {
    grep -E "^${1}=" .env | head -1 | cut -d= -f2- | tr -d "\"'"
}

# O `|| true` em todas: sem ele, uma chave ausente faz o grep devolver erro e o
# `set -e` mata o script AQUI — a mensagem amigável logo abaixo nunca apareceria,
# e o cron registraria uma falha muda.
DB_NOME="$(le_env DB_DATABASE || true)"
DB_USER="$(le_env DB_USERNAME || true)"
DB_SENHA="$(le_env DB_PASSWORD || true)"
# Opcionais: sem PAR e sem R2, o backup é só local (com aviso).
PAR_URL="$(le_env BACKUP_PAR_URL || true)"
R2_ENDPOINT="$(le_env R2_ENDPOINT || true)"
R2_BUCKET="$(le_env R2_BUCKET || true)"
R2_CHAVE="$(le_env R2_ACCESS_KEY_ID || true)"
R2_SEGREDO="$(le_env R2_SECRET_ACCESS_KEY || true)"
R2_REGIAO="$(le_env R2_REGION || true)"
R2_REGIAO="${R2_REGIAO:-auto}"   # o R2 usa "auto"; só muda em teste local com outro S3

if [[ -z "${DB_NOME}" || -z "${DB_USER}" ]]; then
    echo "✗ Não achei DB_DATABASE/DB_USERNAME no .env." >&2
    exit 1
fi

# R2 pela metade é pior que R2 nenhum: o envio falharia toda noite com um erro
# de assinatura difícil de entender. Melhor parar aqui, ANTES do dump, dizendo
# o que falta.
if [[ -n "${R2_ENDPOINT}" ]] && [[ -z "${R2_BUCKET}" || -z "${R2_CHAVE}" || -z "${R2_SEGREDO}" ]]; then
    echo "✗ R2_ENDPOINT está no .env, mas falta R2_BUCKET, R2_ACCESS_KEY_ID ou R2_SECRET_ACCESS_KEY." >&2
    exit 1
fi

# ─── 1. Dump ──────────────────────────────────────────────────────────────────

mkdir -p "${BACKUP_DIR}"
NOME="nfs-${CARIMBO}.sql.gz"
ARQUIVO="${BACKUP_DIR}/${NOME}"

# MYSQL_PWD em vez de -p: senha na linha de comando fica visível em `ps`.
# --single-transaction tira o dump sem travar as tabelas (InnoDB).
# --no-tablespaces: sem ele o mysqldump tenta ler metadado de tablespace, que no
# MySQL 8 exige o privilégio PROCESS — global, que o usuário da aplicação não tem
# (e não deve ter). O dump saía completo assim mesmo, mas cuspindo um "Access
# denied" a cada execução: erro de mentira no log é erro de verdade escondido.
MYSQL_PWD="${DB_SENHA}" mysqldump \
    --user="${DB_USER}" \
    --single-transaction \
    --no-tablespaces \
    --routines \
    --triggers \
    "${DB_NOME}" | gzip > "${ARQUIVO}"

# Dump que falhou no meio ainda deixa arquivo — só que minúsculo.
TAMANHO=$(stat -c%s "${ARQUIVO}")
if (( TAMANHO < 10000 )); then
    echo "✗ Dump saiu com ${TAMANHO} bytes — pequeno demais para ser verdade." >&2
    rm -f "${ARQUIVO}"
    exit 1
fi

echo "✓ Dump local: ${ARQUIVO} ($(du -h "${ARQUIVO}" | cut -f1))"

# ─── 2. Cópias fora da VM ─────────────────────────────────────────────────────
#
# Dois destinos, cada um opcional e independente do outro:
#   2a. Object Storage da Oracle, por PAR   (BACKUP_PAR_URL)
#   2b. Cloudflare R2                       (R2_* — ver DEPLOY.md, seção 9.4)
# Um não substitui o outro: com os dois, a cópia fica em duas empresas.

if [[ -z "${PAR_URL}" && -z "${R2_ENDPOINT}" ]]; then
    echo "⚠ Nenhuma cópia fora da VM configurada (BACKUP_PAR_URL nem R2_*) — o backup existe SÓ nesta VM."
    echo "  Se perder a máquina, perde o backup junto. Ver DEPLOY.md, seção 9."
fi

# ─── 2a. Oracle Object Storage (PAR) ──────────────────────────────────────────

if [[ -n "${PAR_URL}" ]]; then
    # Garante a barra final: o PAR aponta para o "diretório" e o nome vem depois.
    [[ "${PAR_URL}" != */ ]] && PAR_URL="${PAR_URL}/"

    # --fail faz o curl devolver erro em resposta HTTP 4xx/5xx; sem ele, um PAR
    # expirado passaria batido e o script diria que enviou.
    if curl --fail --silent --show-error --max-time 300 \
            -X PUT --upload-file "${ARQUIVO}" "${PAR_URL}${NOME}"; then
        echo "✓ Enviado para o Object Storage: ${NOME}"
    else
        echo "✗ FALHOU o envio para o Object Storage — o dump local está de pé," >&2
        echo "  mas não há cópia fora da VM. Verifique se o PAR expirou." >&2
        exit 1
    fi
fi

# ─── 2b. Cloudflare R2 ────────────────────────────────────────────────────────
#
# O R2 fala o protocolo do S3, e o curl do Ubuntu 24.04 (8.5) já assina esse
# protocolo sozinho (--aws-sigv4). Nada a instalar na VM: nem aws-cli nem
# rclone, que pesariam numa máquina de 1 GB.
#
# O R2 não tem chave "só de escrita" como o PAR da Oracle: a chave daqui é de
# leitura e escrita, restrita a UM bucket. Quem protege os backups de quem
# invadir a VM é a trava do bucket (bucket lock): enquanto ela vale, nenhum
# arquivo pode ser apagado nem sobrescrito, nem com a chave. DEPLOY.md, 9.4.

# Hash do corpo vazio — exigido pelo S3 nas requisições sem corpo (HEAD, GET).
SHA_VAZIO="e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"

r2_curl() {
    # A chave vai pela entrada padrão (--config -), e não na linha de comando:
    # argumento de processo aparece no `ps` para qualquer usuário da máquina —
    # o mesmo motivo do MYSQL_PWD lá em cima.
    printf 'user = "%s:%s"\n' "${R2_CHAVE}" "${R2_SEGREDO}" \
        | curl --config - --fail --silent --show-error --max-time 300 \
               --aws-sigv4 "aws:amz:${R2_REGIAO}:s3" "$@"
}

if [[ -n "${R2_ENDPOINT}" ]]; then
    URL_R2="${R2_ENDPOINT%/}/${R2_BUCKET}/${NOME}"

    # O hash do arquivo vai assinado junto: o R2 recalcula do lado de lá e
    # recusa o envio se um único byte chegar diferente. É a conferência de
    # conteúdo; a de tamanho, logo abaixo, é a de que o arquivo está lá.
    HASH="$(sha256sum "${ARQUIVO}" | cut -d' ' -f1)"

    if ! r2_curl --upload-file "${ARQUIVO}" -H "x-amz-content-sha256: ${HASH}" \
            -o /dev/null "${URL_R2}"; then
        echo "✗ FALHOU o envio para o Cloudflare R2 — o dump local está de pé," >&2
        echo "  mas a cópia no R2 não foi feita. Verifique a chave e o bucket (DEPLOY.md, 9.4)." >&2
        exit 1
    fi

    # Enviou — mas está lá, inteiro? Pergunta ao R2 o tamanho do que ele guardou.
    # O `|| true` é para o set -e não derrubar o script antes da mensagem clara.
    TAMANHO_R2="$(r2_curl --head -H "x-amz-content-sha256: ${SHA_VAZIO}" "${URL_R2}" 2>/dev/null \
        | tr -d '\r' | awk 'tolower($1) == "content-length:" { print $2 }' || true)"

    if [[ "${TAMANHO_R2}" != "${TAMANHO}" ]]; then
        echo "✗ O R2 aceitou o envio, mas o arquivo lá tem '${TAMANHO_R2:-?}' bytes e o local ${TAMANHO}." >&2
        echo "  A cópia no R2 não é confiável — o dump local está de pé." >&2
        exit 1
    fi

    echo "✓ Enviado para o Cloudflare R2 e conferido: ${R2_BUCKET}/${NOME} (${TAMANHO} bytes)"
fi

# ─── 3. Limpeza dos antigos (só do disco local) ───────────────────────────────

# O que está no Object Storage e no R2 NÃO é apagado aqui de propósito: a
# retenção lá fora se configura por regra de ciclo de vida do bucket — assim,
# quem invadir a VM não apaga backup nenhum rodando um script daqui.
find "${BACKUP_DIR}" -name 'nfs-*.sql.gz' -mtime "+${MANTER_DIAS}" -delete

echo "✓ Backup concluído. Locais mantidos: $(ls -1 "${BACKUP_DIR}"/nfs-*.sql.gz 2>/dev/null | wc -l)"
