import { usePaletas } from '@/Components/padaria/ui';
import { FORMATO_ERP, ResumoDoErp, textoSobre } from '@/lib/solicitacoes';

/**
 * O formato do ERP nas telas de Solicitações: a prévia dos itens ao escrever o
 * pedido e o botão do .txt nas listas filtradas por um tipo do ERP. A regra do
 * formato está em lib/solicitacoes.ts (formatarParaErp) e, a que vale, no
 * servidor (FormatoDoErp).
 */

/**
 * O .txt para o ERP: aparece quando a lista está filtrada por um tipo com o
 * formato do ERP. Junta os itens de todos os pedidos da lista (todas as
 * páginas, com a situação e a busca escolhidas), um abaixo do outro.
 *
 * Com lojas no cadastro, o arquivo sai de UMA loja (pedido de 16/12/2026): a
 * escolhida no filtro por loja, com os pedidos dela e os pedidos para todas
 * as lojas. Sem loja escolhida, o botão não baixa e a barra pede a loja.
 */
export function BarraDoErp({ erp, href }: { erp: ResumoDoErp; href: string }) {
    const { p } = usePaletas();
    const semLoja = !!erp.exigeLoja && (erp.loja ?? null) === null;
    const vazio = semLoja || erp.linhas === 0;
    const plural = (n: number, um: string, varios: string) => `${n.toLocaleString('pt-BR')} ${n === 1 ? um : varios}`;
    const daLista = erp.loja != null ? `da loja ${erp.loja} (com os pedidos para todas as lojas)` : 'desta lista';

    return (
        <section className="flex flex-wrap items-center justify-between gap-3 rounded-xl px-4 py-3"
            style={{ background: p.TEAL + '12', border: `1px solid ${p.TEAL}40` }} aria-label="Arquivo para o ERP">
            <div className="min-w-0 text-sm">
                <p className="font-semibold" style={{ color: p.TEXT }}>Arquivo para o ERP · {erp.tipo}{erp.loja != null && ` · Loja ${erp.loja}`}</p>
                <p className="mt-0.5" style={{ color: p.MUTED }}>
                    {semLoja
                        ? <>Escolha a loja no filtro <strong className="font-semibold" style={{ color: p.TEXT }}>Loja</strong>: o arquivo sai com os pedidos de uma loja só (e os pedidos para todas as lojas).</>
                        : vazio
                        ? `Nenhum item para o ERP ${erp.loja != null ? `da loja ${erp.loja} ` : ''}nesta lista.`
                        : <>{plural(erp.linhas, 'item', 'itens')} de {plural(erp.pedidos, 'pedido', 'pedidos')} {daLista}, todas as páginas, um por linha: <span className="font-mono">{FORMATO_ERP}</span></>}
                </p>
                {erp.totalForaDoFormato > 0 && (
                    <p className="mt-1 text-xs" style={{ color: p.TEXT }}>
                        {plural(erp.totalForaDoFormato, 'pedido ficou de fora', 'pedidos ficaram de fora')} por ter texto fora do formato:{' '}
                        <span className="font-mono">{erp.foraDoFormato.join(', ')}{erp.totalForaDoFormato > erp.foraDoFormato.length ? '…' : ''}</span>.
                        O administrador corrige em Todas as solicitações.
                    </p>
                )}
            </div>
            {vazio ? (
                <span className="rounded-md px-3 py-2 text-sm font-medium opacity-50" style={{ border: `1px solid ${p.BORDER}`, color: p.MUTED }} aria-disabled
                    title={semLoja ? 'Escolha a loja primeiro' : undefined}>Baixar .txt</span>
            ) : (
                <a href={href} download className="rounded-md px-3 py-2 text-sm font-semibold transition-opacity hover:opacity-90"
                    style={{ background: p.TEAL, color: textoSobre(p.TEAL) }}>
                    Baixar .txt
                </a>
            )}
        </section>
    );
}

/** Como os itens vão para o setor (e para o ERP), e o que precisa de correção. */
export function PreviaDoErp({ linhas, erros }: { linhas: string[]; erros: string[] }) {
    const { p } = usePaletas();
    const MOSTRAR = 8;

    return (
        <div className="rounded-lg px-3 py-2.5 text-sm" style={{ background: p.BG, border: `1px solid ${erros.length ? p.RED + '66' : p.BORDER}` }} aria-live="polite">
            {linhas.length > 0 && (
                <>
                    <p className="text-xs font-medium" style={{ color: p.MUTED }}>
                        Vai para o setor assim ({linhas.length} {linhas.length === 1 ? 'item' : 'itens'}, formato {FORMATO_ERP}):
                    </p>
                    <pre className="mt-1 overflow-x-auto font-mono text-sm leading-6" style={{ color: p.TEXT }}>
                        {linhas.slice(0, MOSTRAR).join('\n')}
                    </pre>
                    {linhas.length > MOSTRAR && <p className="text-xs" style={{ color: p.MUTED }}>e mais {linhas.length - MOSTRAR}.</p>}
                </>
            )}
            {erros.length > 0 && (
                <ul className={`space-y-0.5 text-xs ${linhas.length ? 'mt-2' : ''}`} style={{ color: p.RED }}>
                    {erros.slice(0, 5).map(e => <li key={e}>{e}</li>)}
                    {erros.length > 5 && <li>E mais {erros.length - 5} com problema.</li>}
                </ul>
            )}
        </div>
    );
}
