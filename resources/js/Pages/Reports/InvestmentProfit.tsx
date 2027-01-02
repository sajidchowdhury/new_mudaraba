import { Head, router } from "@inertiajs/react";
import { useState } from "react";
import { route } from "ziggy-js";
import { AuthenticatedLayout } from "@/Components/layout";
import {
    Card, CardContent, CardDescription, CardHeader, CardTitle,
    Button, Badge, Select, SelectContent, SelectItem, SelectTrigger, SelectValue,
} from "@/Components/ui";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui";
import {
    DollarSign, ChevronLeft, ChevronRight, Calendar, Download, Users,
} from "lucide-react";
import { formatNumber, cn } from "@/lib/utils";
import { PageTransition } from "@/Components/common";

interface GridItem {
    investor_id: number;
    name: string;
    reference: string | null;
    deed_ratio: string;
    investment: number;           // Inv (c)
    investment_ratio: number;     // Inv Ratio (d)
    primary_profit_share: number; // Disbursement Profit (e)
    actual_profit_at_full: number; // Actual Profit (f)
    actual_profit_due: number;    // Profit as per deed % (h)
    advance_difference: number;   // Advance Paid (i)
}

interface Totals {
    investment: number;      // C
    total_estimated: number; // a
    total_actual: number;    // b
    profit_due: number;      // Σ h
    advance_diff: number;    // Σ i
    my_profit: number;       // M/Y
    investor_count: number;
}

interface Props {
    month: string;
    monthLabel: string;
    grid: GridItem[];
    totals: Totals;
    tierFilter: string;
    hasData: boolean;
}

export default function InvestmentProfit({ month, monthLabel, grid, totals, tierFilter, hasData }: Props) {
    const [tier, setTier] = useState(tierFilter ?? "all");

    const navigateMonth = (direction: "prev" | "next") => {
        const date = new Date(month);
        date.setMonth(date.getMonth() + (direction === "next" ? 1 : -1));
        const newMonth = date.toISOString().slice(0, 10);
        router.get(route("reports.investment-profit"), { month: newMonth, tier }, { preserveScroll: true });
    };

    const applyTier = () => {
        router.get(route("reports.investment-profit"), { month, tier }, { preserveScroll: true, preserveState: true });
    };

    const sumRatio = grid.reduce((sum, item) => sum + item.investment_ratio, 0);

    return (
        <AuthenticatedLayout title="Investment Profit Report">
            <Head title={`Investment Profit — ${monthLabel}`} />

            <PageTransition><div className="space-y-6">
                {/* Header */}
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div className="flex items-center gap-3">
                        <div className="size-10 rounded-xl bg-primary-soft flex items-center justify-center">
                            <DollarSign className="size-5 text-primary" />
                        </div>
                        <div>
                            <h1 className="font-display text-2xl font-bold tracking-tight">Investment Profit Report</h1>
                            <p className="text-sm text-muted">Profit Disbursement — {monthLabel}</p>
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
                    </div>
                </div>

                {/* Totals cards */}
                {hasData && (
                    <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                        <Card><CardContent className="p-4">
                            <div className="size-9 rounded-lg bg-primary-soft flex items-center justify-center"><Users className="size-4 text-primary" /></div>
                            <p className="text-xs text-muted mt-3">Total Investment (C)</p>
                            <p className="font-num text-lg font-semibold mt-1">{formatNumber(totals.investment)}</p>
                            <p className="text-[10px] text-muted">{totals.investor_count} investors</p>
                        </CardContent></Card>
                        <Card><CardContent className="p-4">
                            <div className="size-9 rounded-lg bg-success-soft flex items-center justify-center"><DollarSign className="size-4 text-success" /></div>
                            <p className="text-xs text-muted mt-3">Est. Profit (a)</p>
                            <p className="font-num text-lg font-semibold mt-1">{formatNumber(totals.total_estimated)}</p>
                        </CardContent></Card>
                        <Card><CardContent className="p-4">
                            <div className="size-9 rounded-lg bg-accent-soft flex items-center justify-center"><DollarSign className="size-4 text-accent" /></div>
                            <p className="text-xs text-muted mt-3">Actual Profit (b)</p>
                            <p className="font-num text-lg font-semibold mt-1">{formatNumber(totals.total_actual)}</p>
                        </CardContent></Card>
                        <Card><CardContent className="p-4">
                            <div className="size-9 rounded-lg bg-warning-soft flex items-center justify-center"><Users className="size-4 text-warning" /></div>
                            <p className="text-xs text-muted mt-3">M/Y Profit</p>
                            <p className="font-num text-lg font-semibold mt-1">{formatNumber(totals.my_profit)}</p>
                        </CardContent></Card>
                    </div>
                )}

                {/* Tier filter + export */}
                <Card className="print:hidden">
                    <CardContent className="p-4">
                        <div className="flex items-center justify-between gap-4">
                            <div className="flex items-center gap-3">
                                <span className="text-sm font-medium">Filter by Deed %:</span>
                                <Select value={tier} onValueChange={setTier}>
                                    <SelectTrigger className="w-40"><SelectValue /></SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">All</SelectItem>
                                        <SelectItem value="100">100%</SelectItem>
                                        <SelectItem value="80">80%</SelectItem>
                                        <SelectItem value="60">60%</SelectItem>
                                    </SelectContent>
                                </Select>
                                <Button variant="outline" size="sm" onClick={applyTier}>Apply</Button>
                            </div>
                            <Button variant="outline" size="sm" onClick={() => window.open(route("exports.investment-profit") + "?month=" + month)}>
                                <Download className="size-4" /> Export
                            </Button>
                        </div>
                    </CardContent>
                </Card>

                {/* Report table — same columns as the Profit Disbursement page */}
                <Card>
                    <CardHeader>
                        <CardTitle>Investor Comparison — {monthLabel}</CardTitle>
                        <CardDescription>
                            {hasData ? `${grid.length} investors ordered by Sl` : "No profit calculation for this month"}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="p-0">
                        <div className="overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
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
                                    {!hasData || grid.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={7} className="text-center py-12 text-muted">
                                                {hasData ? "No investors match the selected Deed % filter." : `No profit calculation for ${monthLabel}. Finalize sector profits first.`}
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        grid.map((item, i) => (
                                            <TableRow key={item.investor_id}>
                                                <TableCell className="text-center font-num text-muted">{i + 1}</TableCell>
                                                <TableCell className="sticky left-0 bg-surface z-10">
                                                    <div className="flex items-center gap-2">
                                                        <span className="font-medium">{item.name}</span>
                                                        {item.reference && <Badge variant="outline" className="text-[10px]">({item.reference})</Badge>}
                                                    </div>
                                                    <div className="text-[11px] text-muted font-num leading-tight">
                                                        Inv (c) = {formatNumber(item.investment)}
                                                        <br />
                                                        Inv Ratio (d) = {item.investment_ratio.toFixed(6)}
                                                    </div>
                                                </TableCell>
                                                <TableCell className="text-right font-num">{formatNumber(item.primary_profit_share)}</TableCell>
                                                <TableCell className="text-right font-num">{formatNumber(item.actual_profit_at_full)}</TableCell>
                                                <TableCell className="text-center font-num">{formatNumber(Number(item.deed_ratio))}</TableCell>
                                                <TableCell className="text-right font-num">{formatNumber(item.actual_profit_due)}</TableCell>
                                                <TableCell className={cn(
                                                    "text-right font-num font-medium",
                                                    item.advance_difference > 0 ? "text-danger" : item.advance_difference < 0 ? "text-success" : "text-muted",
                                                )}>
                                                    {formatNumber(item.advance_difference)}
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                        </div>

                        {/* Totals row */}
                        {hasData && grid.length > 0 && (
                            <div className="border-t-2 border-primary/30 bg-primary-soft/20">
                                <div className="grid grid-cols-[40px_minmax(200px,1fr)_repeat(5,minmax(120px,1fr))] gap-0">
                                    <div className="p-4" />
                                    <div className="p-4 font-display font-bold">
                                        Total ({totals.investor_count})
                                        <div className="text-[10px] text-muted font-normal font-num">
                                            Inv = {formatNumber(totals.investment)} · Ratio ≈ {sumRatio.toFixed(6)}
                                        </div>
                                    </div>
                                    <div className="p-4 text-right font-num font-bold">{formatNumber(totals.total_estimated)}</div>
                                    <div className="p-4 text-right font-num font-bold">{formatNumber(totals.total_actual)}</div>
                                    <div className="p-4 text-center font-bold text-muted">—</div>
                                    <div className="p-4 text-right font-num font-bold">{formatNumber(totals.profit_due)}</div>
                                    <div className="p-4 text-right font-num font-bold">{formatNumber(totals.advance_diff)}</div>
                                </div>
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div></PageTransition>
        </AuthenticatedLayout>
    );
}
