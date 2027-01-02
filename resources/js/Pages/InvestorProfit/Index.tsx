import { Head, Link, router } from "@inertiajs/react";
import { useRef } from "react";
import { useVirtualizer } from "@tanstack/react-virtual";
import { route } from "ziggy-js";
import { AuthenticatedLayout } from "@/Components/layout";
import {
    Card, CardContent, CardDescription, CardHeader, CardTitle,
    Button, Badge,
} from "@/Components/ui";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui";
import {
    TrendingUp, ChevronLeft, ChevronRight, Calendar, ReceiptText,
    Crown, AlertCircle, Printer, Users,
} from "lucide-react";
import { PageTransition } from "@/Components/common";
import { formatNumber, cn } from "@/lib/utils";

interface GridItem {
    investor_id: number;
    investor_name: string;
    reference: string | null;
    deed_ratio: string;
    investment: number;           // Inv (c) — net investment up to the month
    investment_ratio: number;     // Inv Ratio (d)
    primary_profit_share: number; // Disbursement Profit (e)
    actual_profit_at_full: number; // Actual Profit (f)
    deed_ratio_applied: number;   // Deed % (g)
    actual_profit_due: number;    // Profit as per deed % (h)
    advance_difference: number;   // Advance Paid (i)
}

interface Totals {
    total_estimated: number;      // a
    total_actual: number;         // b
    total_investment: number;     // C
    total_profit_due: number;     // Σ h
    total_advance_diff: number;   // Σ i
    my_profit: number;            // M/Y = b − Σ h
    active_investor_count: number;
    status: string;
}

interface ReceivablePayableItem {
    name: string;
    amount: number;
}

interface ReceivableBlock {
    items: ReceivablePayableItem[];
    my_amount: number;
    total: number;
}

interface PayableBlock {
    items: ReceivablePayableItem[];
    total: number;
}

interface Props {
    month: string;
    monthLabel: string;
    grid: GridItem[];
    totals: Totals | null;
    receivable: ReceivableBlock;
    payable: PayableBlock;
    isCalculated: boolean;
    canEdit: boolean;
}

export default function InvestorProfitIndex({ month, monthLabel, grid, totals, receivable, payable, isCalculated }: Props) {
    // ── Virtualization for large investor lists ──────────────────────────
    // When the table has more than 50 investors, we virtualize the rows so
    // only visible rows + a small overscan are rendered in the DOM.
    const scrollRef = useRef<HTMLDivElement>(null);
    const useVirtual = grid.length > 50;

    const rowVirtualizer = useVirtualizer({
        count: grid.length,
        getScrollElement: () => scrollRef.current,
        estimateSize: () => 49,
        overscan: 8,
        enabled: useVirtual,
    });

    // Σ d over the eligible investors — ≈ 1 by construction
    const sumRatio = grid.reduce((sum, item) => sum + item.investment_ratio, 0);

    const navigateMonth = (direction: "prev" | "next") => {
        const date = new Date(month);
        date.setMonth(date.getMonth() + (direction === "next" ? 1 : -1));
        const newMonth = date.toISOString().slice(0, 10);
        router.get(route("profit.investor.index"), { month: newMonth }, { preserveScroll: true });
    };

    const monthShort = month.slice(0, 7); // YYYY-MM

    return (
        <AuthenticatedLayout title="Profit Disbursement">
            <Head title={`Profit Disbursement — ${monthLabel}`} />

            <PageTransition><div className="space-y-6 print:space-y-2">
                {/* Header with month switcher */}
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 print:hidden">
                    <div className="flex items-center gap-3">
                        <div className="size-10 rounded-xl bg-primary-soft flex items-center justify-center">
                            <ReceiptText className="size-5 text-primary" />
                        </div>
                        <div>
                            <h1 className="font-display text-2xl font-bold tracking-tight">Profit Disbursement : {monthShort}</h1>
                            <p className="text-sm text-muted">Monthly profit distribution to investors</p>
                        </div>
                    </div>
                    <div className="flex items-center gap-2">
                        <Button variant="outline" size="icon" onClick={() => navigateMonth("prev")} aria-label="Previous month">
                            <ChevronLeft className="size-4" />
                        </Button>
                        <div className="flex items-center gap-2 px-4 py-2 rounded-lg border border-border bg-surface">
                            <Calendar className="size-4 text-primary" />
                            <span className="font-medium">{monthLabel}</span>
                        </div>
                        <Button variant="outline" size="icon" onClick={() => navigateMonth("next")} aria-label="Next month">
                            <ChevronRight className="size-4" />
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => window.print()}
                            className="ml-2"
                            title="Print this report"
                        >
                            <Printer className="size-4" />
                            <span className="hidden sm:inline">Print</span>
                        </Button>
                        <Link href={route("profit.sector.index", { month })}>
                            <Button variant="outline" size="sm" className="ml-1">
                                Sector Profit of {monthShort}
                            </Button>
                        </Link>
                    </div>
                </div>

                {/* Print-only title line */}
                <h1 className="hidden print:block font-display text-xl font-bold">
                    Profit Disbursement : {monthShort}
                </h1>

                {/* Not calculated yet banner */}
                {!isCalculated && (
                    <Card className="print:hidden">
                        <CardContent className="p-8 text-center">
                            <AlertCircle className="size-12 text-muted mx-auto mb-4" />
                            <h3 className="font-display text-lg font-semibold">No profit calculation for {monthLabel}</h3>
                            <p className="text-sm text-muted mt-2 max-w-md mx-auto">
                                The M/Y needs to enter sector profits and finalize the month to distribute the profit.
                                Visit the sector profit page to get started.
                            </p>
                            <Link href={route("profit.sector.index", { month })} className="inline-block mt-4">
                                <Button><TrendingUp className="size-4" /> Go to Sector Profit of Month</Button>
                            </Link>
                        </CardContent>
                    </Card>
                )}

                {/* Est. / Actual profit header lines */}
                {isCalculated && totals && (
                    <div className="flex flex-wrap gap-x-8 gap-y-1 font-num text-sm">
                        <p>Est. Profit: <span className="font-bold">{formatNumber(totals.total_estimated)}</span> TK</p>
                        <p>Actual Profit: <span className="font-bold">{formatNumber(totals.total_actual)}</span> TK</p>
                    </div>
                )}

                {/* KPI summary cards */}
                {isCalculated && totals && (
                    <div className="grid grid-cols-3 gap-4 print:hidden">
                        <KpiCard
                            label="Total Investment"
                            value={formatNumber(totals.total_investment)}
                            hint={`${totals.active_investor_count} investors`}
                            tone="primary"
                        />
                        <KpiCard
                            label="Total Actual Profit"
                            value={formatNumber(totals.total_actual)}
                            hint={`Est. ${formatNumber(totals.total_estimated)}`}
                            tone="success"
                        />
                        <KpiCard
                            label="M/Y Profit"
                            value={formatNumber(totals.my_profit)}
                            hint="Company's share"
                            tone="accent"
                        />
                    </div>
                )}

                {/* The main report — Profit Disbursement */}
                {isCalculated && grid.length > 0 && (
                    <Card>
                        <CardHeader className="print:hidden">
                            <CardTitle>Profit Disbursement — {monthLabel}</CardTitle>
                            <CardDescription>
                                {grid.length} investors · amounts in TK
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="p-0">
                            <div ref={scrollRef} className={useVirtual ? "overflow-auto max-h-[600px]" : "overflow-x-auto"}>
                                <Table style={useVirtual ? { tableLayout: "fixed" } : undefined}>
                                    <TableHeader>
                                        <TableRow className={useVirtual ? "sticky top-0 z-20 bg-surface-2 shadow-sm" : ""}>
                                            <TableHead className="w-10 text-center">Sl</TableHead>
                                            <TableHead className="sticky left-0 bg-surface-2 z-10">Investor</TableHead>
                                            <TableHead className="text-right">Disbursement Profit</TableHead>
                                            <TableHead className="text-right">Actual Profit</TableHead>
                                            <TableHead className="text-center">Deed %</TableHead>
                                            <TableHead className="text-right">Profit as per deed %</TableHead>
                                            <TableHead className="text-right">Advance Paid</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {useVirtual ? (
                                            <>
                                                {rowVirtualizer.getVirtualItems().length > 0 && (
                                                    <tr style={{ height: rowVirtualizer.getVirtualItems()[0].start }}>
                                                        <td colSpan={7} />
                                                    </tr>
                                                )}
                                                {rowVirtualizer.getVirtualItems().map((virtualRow) => (
                                                    <Row
                                                        key={grid[virtualRow.index].investor_id}
                                                        item={grid[virtualRow.index]}
                                                        sl={virtualRow.index + 1}
                                                    />
                                                ))}
                                                {rowVirtualizer.getVirtualItems().length > 0 && (() => {
                                                    const last = rowVirtualizer.getVirtualItems().at(-1)!;
                                                    return (
                                                        <tr style={{ height: rowVirtualizer.getTotalSize() - last.end }}>
                                                            <td colSpan={7} />
                                                        </tr>
                                                    );
                                                })()}
                                                <TotalsRow totals={totals} gridLength={grid.length} sumRatio={sumRatio} />
                                            </>
                                        ) : (
                                            <>
                                                {grid.map((item, i) => (
                                                    <Row key={item.investor_id} item={item} sl={i + 1} />
                                                ))}
                                                <TotalsRow totals={totals} gridLength={grid.length} sumRatio={sumRatio} />
                                            </>
                                        )}
                                    </TableBody>
                                </Table>
                            </div>

                            {/* Receivable / Payable block */}
                            {(receivable.items.length > 0 || payable.items.length > 0 || receivable.my_amount !== 0) && (
                                <div className="border-t-2 border-primary/30 bg-primary-soft/10 p-4">
                                    <div className="grid sm:grid-cols-2 gap-6">
                                        <div>
                                            <p className="font-display font-bold text-sm mb-2">*** Receivable From Investors ***</p>
                                            <div className="font-num text-sm">
                                                <div className="flex justify-between py-0.5">
                                                    <span className="font-semibold">M/Y</span>
                                                    <span>{formatNumber(receivable.my_amount)}</span>
                                                </div>
                                                {receivable.items.map((item) => (
                                                    <div key={item.name} className="flex justify-between py-0.5">
                                                        <span>{item.name}</span>
                                                        <span>{formatNumber(item.amount)}</span>
                                                    </div>
                                                ))}
                                                <div className="flex justify-between py-0.5 border-t border-border mt-1 font-bold">
                                                    <span>Total</span>
                                                    <span>{formatNumber(receivable.total)}</span>
                                                </div>
                                            </div>
                                        </div>
                                        <div>
                                            <p className="font-display font-bold text-sm mb-2">*** Payable To Investors ***</p>
                                            <div className="font-num text-sm">
                                                {payable.items.map((item) => (
                                                    <div key={item.name} className="flex justify-between py-0.5">
                                                        <span>{item.name}</span>
                                                        <span>{formatNumber(item.amount)}</span>
                                                    </div>
                                                ))}
                                                {payable.items.length === 0 && (
                                                    <div className="flex justify-between py-0.5 text-muted">
                                                        <span>—</span>
                                                        <span>0</span>
                                                    </div>
                                                )}
                                                <div className="flex justify-between py-0.5 border-t border-border mt-1 font-bold">
                                                    <span>Total</span>
                                                    <span>{formatNumber(payable.total)}</span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            )}
                        </CardContent>
                    </Card>
                )}
            </div></PageTransition>
        </AuthenticatedLayout>
    );
}

/* ── One investor row — legacy Profit Disbursement layout ────────────── */
function Row({ item, sl }: { item: GridItem; sl: number }) {
    const overpaid = item.advance_difference > 0;   // investor received more than their entitlement
    const underpaid = item.advance_difference < 0;  // investor is still owed

    return (
        <TableRow className="hover:bg-surface-2/50">
            <TableCell className="text-center font-num text-muted">{sl}</TableCell>
            <TableCell className="sticky left-0 bg-surface z-10">
                <div className="flex items-center gap-2">
                    <span className="font-medium">{item.investor_name}</span>
                    {item.reference && (
                        <Badge variant="outline" className="text-[10px]">({item.reference})</Badge>
                    )}
                </div>
                <div className="text-[11px] text-muted font-num leading-tight whitespace-nowrap">
                    Inv (c) = {formatNumber(item.investment)}
                    <br />
                    Inv Ratio (d) = {item.investment_ratio.toFixed(6)}
                </div>
            </TableCell>
            <TableCell className="text-right font-num">{formatNumber(item.primary_profit_share)}</TableCell>
            <TableCell className="text-right font-num">{formatNumber(item.actual_profit_at_full)}</TableCell>
            <TableCell className="text-center font-num">{formatNumber(item.deed_ratio_applied)}</TableCell>
            <TableCell className="text-right font-num">{formatNumber(item.actual_profit_due)}</TableCell>
            <TableCell className={cn(
                "text-right font-num font-medium",
                overpaid ? "text-danger" : underpaid ? "text-success" : "text-muted",
            )}>
                {formatNumber(item.advance_difference)}
            </TableCell>
        </TableRow>
    );
}

/* ── Totals row directly under the last investor ─────────────────────── */
function TotalsRow({ totals, gridLength, sumRatio }: { totals: Totals | null; gridLength: number; sumRatio: number }) {
    if (!totals || gridLength === 0) return null;

    return (
        <TableRow className="border-t-2 border-primary/40 bg-primary-soft/20 font-bold">
            <TableCell className="text-center" />
            <TableCell className="sticky left-0 bg-primary-soft/20 z-10">
                <div className="flex items-center gap-2">
                    <Users className="size-4 text-primary" />
                    <span>Total</span>
                </div>
                <div className="text-[11px] text-muted font-num leading-tight whitespace-nowrap">
                    Inv = {formatNumber(totals.total_investment)}
                    <br />
                    Ratio ≈ {sumRatio.toFixed(6)}
                </div>
            </TableCell>
            <TableCell className="text-right font-num">{formatNumber(totals.total_estimated)}</TableCell>
            <TableCell className="text-right font-num">{formatNumber(totals.total_actual)}</TableCell>
            <TableCell className="text-center text-muted">—</TableCell>
            <TableCell className="text-right font-num">{formatNumber(totals.total_profit_due)}</TableCell>
            <TableCell className="text-right font-num">{formatNumber(totals.total_advance_diff)}</TableCell>
        </TableRow>
    );
}

function KpiCard({ label, value, hint, tone }: { label: string; value: string; hint: string; tone: string }) {
    const icons: Record<string, typeof TrendingUp> = {
        primary: TrendingUp,
        success: ReceiptText,
        accent: Crown,
    };
    const Icon = icons[tone] ?? TrendingUp;
    return (
        <Card>
            <CardContent className="p-4">
                <div className="size-9 rounded-lg bg-primary-soft flex items-center justify-center">
                    <Icon className={cn("size-4", tone === "primary" && "text-primary", tone === "success" && "text-success", tone === "accent" && "text-accent")} />
                </div>
                <p className="text-xs text-muted mt-3">{label}</p>
                <p className="font-num text-xl font-semibold mt-1">{value}</p>
                <p className="text-[10px] text-muted mt-1">{hint}</p>
            </CardContent>
        </Card>
    );
}
