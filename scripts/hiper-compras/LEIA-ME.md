# Trazer os dados do Hiper Compras

O Hiper Compras (Padaria, Cadastro de produtos e o controle da Campanha de
aniversário) agora mora neste sistema. Este roteiro copia para cá o que já
existe lá: lojas, notas da Padaria, transferências, os acordos da campanha (com
plano de parcelas e pagamentos) e as notas que os abatem, as fichas do Cadastro
(com fotos e comentários), o formulário da ficha e o histórico de ações (quem
fez o quê, e quando), que vira um arquivo de consulta do admin em **Compras →
Histórico do Hiper Compras**.

Não vêm: a área "Fornecedores" do Hiper (qual comprador cuida de cada
fornecedor) e as senhas. O catálogo de fornecedores do Hiper não vira linha
nenhuma aqui: serve só para ligar notas sem CNPJ ao fornecedor certo do
cadastro daqui.

A carta da campanha (texto, base de faturamento e prévia) continua a deste
sistema. A lista de "atendidos" que existia aqui vira acordos pelo comando
`campanha:trazer-atendidos` (passo 3), sem mudar as tabelas antigas.

São dois passos: **exportar** do MongoDB do Hiper Compras (só leitura) e
**importar** aqui (só nas tabelas novas).

## O que a importação garante

- Grava só nas tabelas novas (`lojas`, `padaria_*`, `fichas_cadastro`,
  `ficha_*`, `usuario_acessos`). **Nada que já existe aqui é alterado.**
- Pode rodar de novo: cada registro guarda o `_id` de origem, e o que já veio é
  pulado. Nada duplica.
- Loja com o mesmo código ou nome de uma que já existe aqui é reaproveitada,
  sem mudar. NF-e que já foi lançada aqui é pulada (e aparece no relatório).
- O cadastro de fornecedores **não ganha linhas**: a nota se liga ao
  fornecedor que já existe (pelo CNPJ ou nome) ou fica só com o nome que veio.
  Para criar os que faltam, use `--criar-fornecedores`.
- As contas casam pelo e-mail. Quem não tem conta aqui continua com o nome nas
  fichas e nos acordos, mas sem receber avisos: o relatório lista essas pessoas
  (nome e e-mail) para o admin criar as contas em **Usuários**. Nenhuma conta é
  criada pela importação.
- Acordo excluído no Hiper vem escondido (como lá); pagamento estornado vem
  marcado como estornado. A NF-e da campanha que já existir aqui (na Campanha ou
  na Padaria) é pulada e aparece no relatório.
- Foto com o prazo de 14 dias vencido não vem (no Hiper ela já teria sumido).

## Quando fazer

Escolha um horário sem uso (o mesmo do deploy). Do momento da exportação em
diante, **lance as notas só no sistema novo**: o que for lançado no Hiper
Compras depois da exportação não vem (dá para exportar e importar de novo, e
só o que é novo entra, mas uma nota editada lá depois de importada não é
atualizada aqui).

## 1. Exportar (no computador, de dentro da pasta do Hiper Compras)

Precisa do Node e da pasta `api` do Hiper Compras com `npm install` feito e o
`.env` dela (é de lá que sai o `MONGODB_URI`; ele não é impresso).

```bash
cd <pasta do Hiper Compras>/api
node <pasta deste repositório>/scripts/hiper-compras/exportar.cjs C:/hiper-exportacao
```

No fim aparecem as contagens (usuários, lojas, notas, transferências, fichas,
fotos). A pasta `C:/hiper-exportacao` tem **dados da empresa**: não vai para o
Git, nem para chat, nem para e-mail.

## 2. Levar a pasta para o servidor

```bash
scp -r -i ~/.ssh/nfs_deploy C:/hiper-exportacao ubuntu@<servidor>:/tmp/hiper-exportacao
```

## 3. Importar (no servidor, depois do deploy que trouxe as tabelas novas)

**Jeito recomendado: um comando só, com conferência.**

```bash
cd /var/www/nfs && bash scripts/hiper-compras/importar-e-conferir.sh /tmp/hiper-exportacao
```

Ele faz o backup, mostra a simulação e pede um **SIM**; põe o site em
manutenção por alguns minutos; transforma a lista de atendidos em acordos;
importa; e confere duas coisas antes de religar o site:

- **`dados:conferir`**: nenhuma tabela do sistema mudou, a não ser as que a
  importação preenche. Se alguma mudou, o site **fica em manutenção** até
  alguém olhar (o backup está de pé).
- **`hiper:conferir`**: a exportação, registro por registro e centavo por
  centavo, contra o banco: o que veio, o que ficou de fora e por quê (NF-e já
  lançada aqui, foto com prazo vencido...) e o que falta. Termina com ✓ quando
  não falta nada e todos os valores batem.

O `hiper:conferir` pode rodar sozinho a qualquer hora (só lê):
`php artisan hiper:conferir /tmp/hiper-exportacao`.

**Passo a passo à mão** (o mesmo que o script faz). Antes, um backup:

```bash
cd /var/www/nfs && sudo bash scripts/backup.sh
```

Primeiro, a lista de atendidos da campanha que já existia aqui vira acordos
(simule antes; as tabelas antigas só são lidas):

```bash
php artisan campanha:trazer-atendidos --simular
php artisan campanha:trazer-atendidos
```

Ele avisa os atendidos sem meta (não viram acordo) e, depois da importação
abaixo, o relatório do Hiper avisa os fornecedores que estavam nas duas listas:
confira esses em **Campanha → Acordos** (buscar pelo nome) e exclua o repetido.

Primeiro **simule**: confere tudo e mostra o relatório, sem gravar nada.

```bash
cd /var/www/nfs
php artisan hiper:importar /tmp/hiper-exportacao --simular --com-acessos
```

Leia o relatório (quantas notas, quais NF-e já existiam, quem ficou sem conta).
Estando certo, rode de verdade:

```bash
php artisan hiper:importar /tmp/hiper-exportacao --com-acessos
```

- `--com-acessos` acha a conta daqui de cada pessoa do Hiper (pelo e-mail;
  sem e-mail igual, pelo **nome**, só quando há uma única conta compatível) e
  dá a ela as telas que usava no Hiper: quem tinha Padaria, Cadastro ou
  Campanha passa a um perfil igual ao atual mais essas telas (ex.: "Compras +
  Cadastro"), e a função no Cadastro (comprador ou auxiliar) vem junto. Nunca
  tira tela de ninguém. O relatório lista cada troca de perfil.
- **Fornecedor nas duas listas da campanha** (acordo no Hiper e na lista de
  atendidos daqui): vale o acordo do Hiper, e a cópia da lista de atendidos
  fica escondida (não apagada; a lista original não muda). A planilha dos
  casos sai com `php artisan campanha:repetidos --csv=arquivo.csv`, e para
  valer o da lista de atendidos num fornecedor:
  `php artisan campanha:repetidos --valer-o-dos-atendidos=<id do acordo>`.
- `--criar-fornecedores` cria no cadastro de fornecedores os que as notas
  trazem e não existem aqui (em maiúsculas, com o CNPJ formatado). Sem ele, o
  cadastro fica como está.

No fim aparece a memória usada (no teste, 1.500 notas: 4 s e 34 MB).

## 4. Depois

```bash
rm -rf /tmp/hiper-exportacao
```

E apague também a pasta de exportação do computador.

Confira no sistema: **Padaria → Visão geral** (totais), **Padaria → Lojas**
(CNPJ de cada loja, que escolhe a loja sozinho na DANFE), **Campanha →
Acordos** e **Campanha → Painel** (saldos) e **Cadastro** (fichas em aberto).
Quem vai usar precisa de um **perfil de acesso** com essas telas (Padaria,
Cadastro, Campanha), escolhido em **Configurações › Usuários**.
