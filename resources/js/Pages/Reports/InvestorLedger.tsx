import { Head, router } from "@inertiajs/react";
import { useState } from "react";
import { route } from "ziggy-js";
import { AuthenticatedLayout } from "@/Components/layout";
import {
    Card, CardContent, CardDescription, CardHeader, CardTitle,
    Button, Badge, Input, Label, Combobox, type ComboboxOption,
} from "@/Components/ui";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui";
import { ScrollText, Search, Download, ReceiptText } from "lucide-react";
import { formatNumber, cn } from "@/lib/utils";
import { PageTransition } from "@/Components/common";

interface LedgerEntry {
    month: string;
    date: string | null;
    disbursement_profit: number;
    actual_profit: number;
    deed_ratio: number;
    profit_per_deed: number;
    advance_paid: number;
    adjustment: number;
}

interface InvestorOption {
    id: number; name: string; reference: string | null; deed_ratio: string;
}

interface InvestorInfo {
    id: number; name: string; reference: string | null; deed_ratio: string;
    opening_balance: number;
}

interface Summary {
    total_entries: number;
    total_advance_paid: number;
    total_adjustment: number;
    final_balance: number;
}

interface Props {
    investors: InvestorOption[];
    selectedId: number | null;
    investor: InvestorInfo | null;
    ledger: LedgerEntry[];
    filters: { date_from: string | null; date_to: string | null };
    summary: Summary;
}

/** Today (YYYY-MM-DD) — the default for the date range on a fresh visit. */
const TODAY = new Date().toISOString().slice(0, 10);

export default function InvestorLedger({ investors, selectedId, investor, ledger, filters, summary }: Props) {
    const [selectedInvestor, setSelectedInvestor] = useState(selectedId ? String(selectedId) : "");
    // Date range defaults to today on a fresh visit; a prior Generate keeps its own values.
    const [dateFrom, setDateFrom] = useState(filters.date_from ?? TODAY);
    const [dateTo, setDateTo] = useState(filters.date_to ?? TODAY);

    // Searchable investor picker — same component as the Investments page.
    const investorOptions: ComboboxOption[] = investors.map((inv) => ({
        value: String(inv.id),
        label: inv.name,
        hint: `Deed ${inv.deed_ratio}%`,
    }));

    const applyFilters = () => {
        const params: Record<string, string> = {};
        if (selectedInvestor) params.investor_id = selectedInvestor;
        if (dateFrom) params.date_from = dateFrom;
        if (dateTo) params.date_to = dateTo;
        router.get(route("reports.investor-ledger"), params, { preserveScroll: true, preserveState: true });
    };

    return (
        <AuthenticatedLayout title="Investor Ledger">
            <Head title="Investor Ledger Report" />

            <PageTransition><div className="space-y-6">
                {/* Header */}
                <div className="flex items-center gap-3">
                    <div className="size-10 rounded-xl bg-primary-soft flex items-center justify-center">
                        <ScrollText className="size-5 text-primary" />
                    </div>
                    <div>
                        <h1 className="font-display text-2xl font-bold tracking-tight">Investor Ledger Report</h1>
                        <p className="text-sm text-muted">Monthly profit distribution with adjustments and final balance</p>
                    </div>
                </div>

                {/* Filters */}
                <Card>
                    <CardContent className="p-4">
                        <div className="grid sm:grid-cols-4 gap-3">
                            <div className="space-y-1.5">
                                <Label>Investor</Label>
                                <Combobox
                                    options={investorOptions}
                                    value={selectedInvestor}
                                    onChange={setSelectedInvestor}
                                    placeholder="Search and select investor…"
                                    searchPlaceholder="Search by name or deed tier…"
                                    emptyText="No investor matches your search."
                                    clearable
                                    clearLabel="All investors"
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label>From Month</Label>
                                <Input type="date" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} className="font-num" />
                            </div>
                            <div className="space-y-1.5">
                                <Label>To Month</Label>
                                <Input type="date" value={dateTo} onChange={(e) => setDateTo(e.target.value)} className="font-num" />
                            </div>
                            <div className="flex items-end">
                                <Button onClick={applyFilters} className="w-full">
                                    <Search className="size-4" /> Generate
                                </Button>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {/* Investor info (when selected) */}
                {investor && (
                    <>
                        <Card>
                            <CardContent className="p-6">
                                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                                    <div className="flex items-center gap-4">
                                        <div className="size-12 rounded-xl bg-gradient-to-br from-primary to-emerald-600 flex items-center justify-center text-white font-bold text-lg">
                                            {investor.name.split(" ").map(n => n[0]).slice(0, 2).join("")}
                                        </div>
                                        <div>
                                            <h2 className="font-display text-xl font-bold">{investor.name}</h2>
                                            <div className="flex items-center gap-2 mt-1">
                                                <Badge variant={investor.deed_ratio === "100" ? "success" : investor.deed_ratio === "80" ? "warning" : "info"}>
                                                    Deed {investor.deed_ratio}%
                                                </Badge>
                                                {investor.reference && <Badge variant="outline">Ref: {investor.reference}</Badge>}
                                            </div>
                                        </div>
                                    </div>
                                    <div className="text-right">
                                        <p className="text-xs text-muted">Capital Balance</p>
                                        <p className="font-num text-lg font-bold">{formatNumber(investor.opening_balance)}</p>
                                    </div>
                                </div>
                            </CardContent>
                        </Card>

                        {/* Ledger table — legacy investor report columns */}
                        <Card>
                            <CardHeader>
                                <div className="flex items-center justify-between">
                                    <div>
                                        <CardTitle>Profit Ledger</CardTitle>
                                        <CardDescription>Month-by-month profit distribution and adjustments</CardDescription>
                                    </div>
                                    <Button variant="outline" size="sm" onClick={() => window.open(route("exports.investor-ledger") + "?investor_id=" + selectedInvestor + (dateFrom ? "&date_from=" + dateFrom : "") + (dateTo ? "&date_to=" + dateTo : ""))}>
                                        <Download className="size-4" /> Export
                                    </Button>
                                </div>
                            </CardHeader>
                            <CardContent className="p-0">
                                <div className="rounded-lg border border-border overflow-x-auto">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>Month</TableHead>
                                                <TableHead>Date</TableHead>
                                                <TableHead className="text-right">Disbursement Profit</TableHead>
                                                <TableHead className="text-right">Actual Profit</TableHead>
                                                <TableHead className="text-center">Deed %</TableHead>
                                                <TableHead className="text-right">Profit as per deed %</TableHead>
                                                <TableHead className="text-right">Advance Paid</TableHead>
                                                <TableHead className="text-right">Adv. Profit Adjustment</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {ledger.length === 0 ? (
                                                <TableRow>
                                                    <TableCell colSpan={8} className="text-center py-12 text-muted">
                                                        No profit records found for the selected period.
                                                    </TableCell>
                                                </TableRow>
                                            ) : (
                                                ledger.map((entry, i) => (
                                                    <TableRow key={i}>
                                                        <TableCell className="font-num whitespace-nowrap">{entry.month}</TableCell>
                                                        <TableCell className="font-num whitespace-nowrap">{entry.date ?? "—"}</TableCell>
                                                        <TableCell className="text-right font-num">{formatNumber(entry.disbursement_profit)}</TableCell>
                                                        <TableCell className="text-right font-num">{formatNumber(entry.actual_profit)}</TableCell>
                                                        <TableCell className="text-center font-num">{formatNumber(entry.deed_ratio)}</TableCell>
                                                        <TableCell className="text-right font-num">{formatNumber(entry.profit_per_deed)}</TableCell>
                                                        <TableCell className={cn(
                                                            "text-right font-num font-medium",
                                                            entry.advance_paid > 0 ? "text-danger" : entry.advance_paid < 0 ? "text-success" : "text-muted",
                                                        )}>
                                                            {formatNumber(entry.advance_paid)}
                                                        </TableCell>
                                                        <TableCell className="text-right font-num text-warning">
                                                            {entry.adjustment !== 0 ? `−${formatNumber(entry.adjustment)}` : "—"}
                                                        </TableCell>
                                                    </TableRow>
                                                ))
                                            )}
                                            {ledger.length > 0 && (
                                                <TableRow className="border-t-2 border-primary/40 bg-primary-soft/20 font-bold">
                                                    <TableCell colSpan={6}>
                                                        <div className="flex items-center gap-2">
                                                            <ReceiptText className="size-4 text-primary" />
                                                            Final Balance = Σ Advance Paid − Σ Adv. Profit Adjustment
                                                        </div>
                                                    </TableCell>
                                                    <TableCell className="text-right font-num">
                                                        {formatNumber(summary.total_advance_paid)}
                                                    </TableCell>
                                                    <TableCell className="text-right font-num">
                                                        {summary.total_adjustment !== 0 ? `−${formatNumber(summary.total_adjustment)}` : "—"}
                                                    </TableCell>
                                                </TableRow>
                                            )}
                                            {ledger.length > 0 && (
                                                <TableRow className="bg-primary-soft/20 font-bold">
                                                    <TableCell colSpan={7} className="text-right">Final Balance</TableCell>
                                                    <TableCell className={cn(
                                                        "text-right font-num",
                                                        summary.final_balance >= 0 ? "text-danger" : "text-success",
                                                    )}>
                                                        {formatNumber(summary.final_balance)}
                                                    </TableCell>
                                                </TableRow>
                                            )}
                                        </TableBody>
                                    </Table>
                                </div>
                            </CardContent>
                        </Card>
                    </>
                )}

                {!investor && (
                    <Card>
                        <CardContent className="p-12 text-center">
                            <ScrollText className="size-12 text-muted mx-auto mb-4" />
                            <h3 className="font-display text-lg font-semibold">Select an Investor</h3>
                            <p className="text-sm text-muted mt-2">Choose an investor above to generate their ledger report.</p>
                        </CardContent>
                    </Card>
                )}
            </div></PageTransition>
        </AuthenticatedLayout>
    );
}
