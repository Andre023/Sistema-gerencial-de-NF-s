#!/usr/bin/env bash
#
# Importa o Hiper Compras com conferência dos dois lados, num comando só.
#
# Uso, no servidor, depois do deploy que trouxe as tabelas novas:
#     cd /var/www/nfs && bash scripts/hiper-compras/importar-e-conferir.sh /tmp/hiper-exportacao
#
# O que ele faz, nesta ordem:
#   1. backup do banco (o mesmo do cron e do deploy);
#   2. SIMULAÇÃO da campanha e da importação (nada gravado) e pede um SIM;
#   3. site em manutenção (ninguém mexendo) e fotografia de todas as tabelas;
#   4. campanha:trazer-atendidos e hiper:importar --com-acessos;
#   5. confere que nenhuma tabela do sistema mudou, a não ser as que a
#      importação preenche (dados:conferir) — se mudou, o site FICA em
#      manutenção até alguém olhar;
#   6. confere a importação registro por registro e centavo por centavo
#      contra a exportação (hiper:conferir);
#   7. grava a planilha dos fornecedores que estavam nas duas listas da
#      campanha (vale o acordo do Hiper; campanha:repetidos) e religa o site.
#
# Pode rodar de novo com uma exportação mais nova: o que já veio é pulado.
#
set -euo pipefail

APP_DIR="${NFS_APP_DIR:-/var/www/nfs}"
PASTA="${1:-}"

# Só para o ensaio geral no computador (Docker): sem sudo, sem backup do
# servidor e sem a pergunta. No servidor, nunca defina estas variáveis.
ENSAIO="${NFS_ENSAIO:-0}"

cd "${APP_DIR}"

if [[ -z "${PASTA}" || ! -f "${PASTA}/manifesto.json" ]]; then
    echo "✗ Informe a pasta da exportação do Hiper Compras (a que tem manifesto.json)." >&2
    echo "  Ex.: bash scripts/hiper-compras/importar-e-conferir.sh /tmp/hiper-exportacao" >&2
    exit 1
fi

# As tabelas que a importação (e o trazer-atendidos) preenchem. Todas são das
# PRs do Hiper Compras e dos perfis de acesso (quem usava Cadastro ou Padaria
# no Hiper ganha essas telas); nenhuma tabela do sistema que já existia está aqui.
TABELAS_DO_HIPER="lojas,padaria_*,campanha_acordos,campanha_acordo_parcelas,campanha_pagamentos,campanha_notas,campanha_nota_itens,fichas_cadastro,ficha_*,hiper_historico,usuario_acessos,perfis_acesso,usuario_perfil_acesso"

# ─── 1. Backup ───────────────────────────────────────────────────────────────
if [[ "${ENSAIO}" != "1" ]]; then
    echo "→ Backup antes de qualquer alteração..."
    sudo bash scripts/backup.sh
fi

# ─── 2. Simulação ────────────────────────────────────────────────────────────
echo
echo "→ SIMULAÇÃO (nada é gravado): lista de atendidos da campanha..."
php artisan campanha:trazer-atendidos --simular
echo
echo "→ SIMULAÇÃO (nada é gravado): importação do Hiper Compras..."
php artisan hiper:importar "${PASTA}" --simular --com-acessos
echo

if [[ "${ENSAIO}" != "1" ]]; then
    read -r -p "Leu o relatório da simulação e está certo? Digite SIM para importar de verdade: " RESPOSTA
    if [[ "${RESPOSTA}" != "SIM" ]]; then
        echo "Nada foi importado."
        exit 1
    fi
fi

# ─── 3. Manutenção e fotografia ──────────────────────────────────────────────
MANTER_MANUTENCAO=0
religar() {
    if [[ "${MANTER_MANUTENCAO}" == "1" ]]; then
        echo
        echo "✗ O site FICOU EM MANUTENÇÃO de propósito: uma tabela do sistema que não" >&2
        echo "  é do Hiper mudou (veja a lista acima). Confira antes de religar com" >&2
        echo "  'php artisan up'. O backup desta rodada está em /var/backups/nfs." >&2
    else
        php artisan up > /dev/null 2>&1 || rm -f storage/framework/down
    fi
    if [[ "${ENSAIO}" != "1" ]]; then
        # Os arquivos criados agora (log, fotos) também precisam do grupo do site
        sudo chown -R ubuntu:www-data storage bootstrap/cache
        sudo chmod -R ug+rwX storage bootstrap/cache
    fi
}

echo "→ Entrando em manutenção (alguns minutos)..."
php artisan down --retry=60 > /dev/null 2>&1 || true
trap religar EXIT

FOTOGRAFIA="storage/app/conferencia/antes-da-importacao-$(date '+%Y%m%d-%H%M%S').json"
php artisan dados:conferir --salvar="${FOTOGRAFIA}"

# ─── 4. Importação ───────────────────────────────────────────────────────────
echo
echo "→ Lista de atendidos da campanha vira acordos..."
php artisan campanha:trazer-atendidos
echo
echo "→ Importando o Hiper Compras..."
php artisan hiper:importar "${PASTA}" --com-acessos

# ─── 5. Nada do sistema mudou além das tabelas do Hiper ──────────────────────
echo
echo "→ Conferindo que as tabelas do sistema não mudaram (só as do Hiper podem)..."
if ! php artisan dados:conferir --comparar="${FOTOGRAFIA}" --permitir="${TABELAS_DO_HIPER}"; then
    MANTER_MANUTENCAO=1
    exit 1
fi

# ─── 6. A importação, registro por registro ──────────────────────────────────
echo
echo "→ Conferindo a importação, registro por registro e centavo por centavo..."
if ! php artisan hiper:conferir "${PASTA}"; then
    echo
    echo "⚠ A importação tem diferenças (listadas acima). Os dados que já existiam" >&2
    echo "  estão intactos e o site volta ao ar; resolva o motivo e rode de novo." >&2
    exit 1
fi

# ─── 7. Fornecedores que estavam nas duas listas da campanha ─────────────────
echo
echo "→ Fornecedores que estavam nas duas listas da campanha (vale o acordo do Hiper)..."
php artisan campanha:repetidos --csv="storage/app/conferencia/repetidos-da-campanha-$(date '+%Y%m%d-%H%M%S').csv"

echo
echo "✓ Importação concluída e conferida. O site volta ao ar agora."
