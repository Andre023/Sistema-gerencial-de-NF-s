#!/usr/bin/env bash
#
# Traz um backup do Cloudflare R2 de volta para a VM.
#
# Backup fora da VM só vale se voltar: este script lista o que está no R2 e baixa
# um arquivo, que depois passa pelo testar-restore.sh como qualquer outro. É o
# mesmo caminho do dia em que a VM for perdida — só que numa VM nova.
#
# Só lê do R2: não apaga nem altera nada lá, e não encosta no banco.
#
# Uso (no servidor):
#     sudo bash scripts/baixar-backup-r2.sh                              # lista os 15 mais recentes
#     sudo bash scripts/baixar-backup-r2.sh nfs-2026-12-08-020000.sql.gz   # baixa esse
#
set -euo pipefail

# O dump traz e-mails e hashes de senha: o arquivo baixado nasce legível só pelo dono.
umask 077

APP_DIR="/var/www/nfs"
DESTINO="/var/backups/nfs/do-r2"

cd "${APP_DIR}"

le_env() {
    grep -E "^${1}=" .env | head -1 | cut -d= -f2- | tr -d "\"'"
}

R2_ENDPOINT="$(le_env R2_ENDPOINT || true)"
R2_BUCKET="$(le_env R2_BUCKET || true)"
R2_CHAVE="$(le_env R2_ACCESS_KEY_ID || true)"
R2_SEGREDO="$(le_env R2_SECRET_ACCESS_KEY || true)"
R2_REGIAO="$(le_env R2_REGION || true)"
R2_REGIAO="${R2_REGIAO:-auto}"

if [[ -z "${R2_ENDPOINT}" || -z "${R2_BUCKET}" || -z "${R2_CHAVE}" || -z "${R2_SEGREDO}" ]]; then
    echo "✗ O R2 não está configurado no .env (R2_ENDPOINT, R2_BUCKET, R2_ACCESS_KEY_ID, R2_SECRET_ACCESS_KEY)." >&2
    exit 1
fi

SHA_VAZIO="e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"

# Mesma assinatura do backup.sh: a chave entra pela entrada padrão, não pelo `ps`.
r2_curl() {
    printf 'user = "%s:%s"\n' "${R2_CHAVE}" "${R2_SEGREDO}" \
        | curl --config - --fail --silent --show-error --max-time 300 \
               --aws-sigv4 "aws:amz:${R2_REGIAO}:s3" \
               -H "x-amz-content-sha256: ${SHA_VAZIO}" "$@"
}

BASE="${R2_ENDPOINT%/}/${R2_BUCKET}"
NOME="${1:-}"

# ─── Sem argumento: lista ─────────────────────────────────────────────────────

if [[ -z "${NOME}" ]]; then
    # ListObjectsV2 devolve até 1000 nomes. Com a regra de ciclo de vida do
    # bucket (DEPLOY.md, 9.4), o R2 guarda bem menos que isso.
    LISTA="$(r2_curl "${BASE}?list-type=2&prefix=nfs-")"

    echo "Backups no R2 (${R2_BUCKET}), do mais recente para o mais antigo:"
    echo "${LISTA}" | grep -o '<Key>[^<]*</Key>' | sed -e 's/<Key>//' -e 's#</Key>##' \
        | sort -r | head -15 | sed 's/^/   /'
    echo
    echo "Para baixar um:  sudo bash scripts/baixar-backup-r2.sh <nome>"
    exit 0
fi

# ─── Com argumento: baixa ─────────────────────────────────────────────────────

# Só nome de backup, nada de caminho: "../" ou "/" aqui gravaria fora da pasta.
if [[ ! "${NOME}" =~ ^nfs-[0-9]{4}-[0-9]{2}-[0-9]{2}-([0-9]{4}|[0-9]{6})\.sql\.gz$ ]]; then
    echo "✗ Nome inválido: ${NOME} (esperado algo como nfs-2026-12-08-020000.sql.gz)" >&2
    exit 1
fi

mkdir -p "${DESTINO}"
ARQUIVO="${DESTINO}/${NOME}"

echo "→ Baixando ${R2_BUCKET}/${NOME} ..."
r2_curl -o "${ARQUIVO}" "${BASE}/${NOME}"

# gzip -t lê o arquivo inteiro e confere o CRC: pega download cortado no meio.
if ! gzip -t "${ARQUIVO}" 2>/dev/null; then
    echo "✗ O arquivo baixado não é um gzip íntegro: ${ARQUIVO}" >&2
    exit 1
fi

echo "✓ Baixado e íntegro: ${ARQUIVO} ($(du -h "${ARQUIVO}" | cut -f1))"
echo
echo "Para conferir que ele restaura (banco descartável, produção intocada):"
echo "    sudo bash scripts/testar-restore.sh ${ARQUIVO}"
