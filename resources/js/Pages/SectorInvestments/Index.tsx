import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";
import { route } from "ziggy-js";
import { AuthenticatedLayout } from "@/Components/layout";
import {
    Card, CardContent, CardDescription, CardHeader, CardTitle,
    Button, Badge, Input, Label, Select, SelectContent, SelectItem, SelectTrigger, SelectValue,
} from "@/Components/ui";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui";
import {
    Layers, ArrowUpCircle, ArrowDownCircle, Trash2, Search,
    AlertCircle,
} from "lucide-react";
import { formatBDT, cn } from "@/lib/utils";
import { toast } from "sonner";
import { PageTransition } from "@/Components/common";

interface Transaction {
    id: number;
    sector_name: string;
    sector_id: number;
    amount: number;
    type: string;
    transaction_date: string;
    remarks: string | null;
    created_by: string;
    created_at: string;
}

interface PaginatedTransactions {
    data: Transaction[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    links: { url: string | null; label: string; active: boolean }[];
}

interface SectorOption {
    id: number;
    name: string;
    /** Current sector balance from the cumulative due ledger. */
    balance: number;
}

interface Props {
    transactions: PaginatedTransactions;
    sectors: SectorOption[];
    filters: { sector_id?: string; type?: string };
}

export default function SectorInvestmentsIndex({ transactions, sectors, filters }: Props) {
    const [sectorFilter, setSectorFilter] = useState(filters.sector_id || "all");
    const [typeFilter, setTypeFilter] = useState(filters.type || "all");

    // ── Multi-sector Add/Withdraw form (same interaction pattern as the
    //    Sector Profit grid: one row per sector, shared date/remarks, one save) ──
    const [type, setType] = useState<"add" | "withdraw">("add");
    const [transactionDate, setTransactionDate] = useState(new Date().toISOString().slice(0, 10));
    const [remarks, setRemarks] = useState("");
    const [amounts, setAmounts] = useState<Record<number, string>>({});
    const [processing, setProcessing] = useState(false);

    // Rows with a filled amount (> 0) — only these are submitted.
    const filledRows = sectors
        .map((sector) => ({ sector, amount: parseFloat(amounts[sector.id] ?? "") || 0 }))
        .filter((row) => row.amount > 0);
    const totalAmount = filledRows.reduce((sum, row) => sum + row.amount, 0);

    const setAmount = (sectorId: number, value: string) => {
        setAmounts((prev) => ({ ...prev, [sectorId]: value }));
    };

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        if (filledRows.length === 0) return;
        setProcessing(true);
        router.post(route("sector-investments.store"), {
            type,
            transaction_date: transactionDate,
            remarks,
            items: filledRows.map((row) => ({
                sector_id: row.sector.id,
                amount: row.amount,
            })),
        }, {
            preserveScroll: true,
            onFinish: () => setProcessing(false),
            onSuccess: () => {
                toast.success(
                    type === "add"
                        ? `${formatBDT(totalAmount)} allocated to ${filledRows.length} sector${filledRows.length === 1 ? "" : "s"}`
                        : `${formatBDT(totalAmount)} withdrawn from ${filledRows.length} sector${filledRows.length === 1 ? "" : "s"}`,
                );
                setAmounts({});
                setRemarks("");
            },
            onError: () => toast.error("Failed to record sector investment"),
        });
    };

    const handleDelete = (id: number) => {
        if (!confirm("Delete this sector investment? The ledger will be rolled back.")) return;
        router.delete(route("sector-investments.destroy", id), {
            preserveScroll: true,
            onSuccess: () => toast.success("Investment deleted and ledger rolled back"),
            onError: () => toast.error("Failed to delete investment"),
        });
    };

    // ── Filter ─────────────────────────────────────────────────────────
    const applyFilter = () => {
        const params: Record<string, string> = {};
        if (sectorFilter !== "all") params.sector_id = sectorFilter;
        if (typeFilter !== "all") params.type = typeFilter;
        router.get(route("sector-investments.index"), params, { preserveScroll: true });
    };

    return (
        <AuthenticatedLayout title="Sector Investments">
            <Head title="Sector Investments" />

            <PageTransition><div className="space-y-6">
                {/* Header */}
                <div className="flex items-center gap-3">
                    <div className="size-10 rounded-xl bg-primary-soft flex items-center justify-center">
                        <Layers className="size-5 text-primary" />
                    </div>
                    <div>
                        <h1 className="font-display text-2xl font-bold tracking-tight">Sector Investments</h1>
                        <p className="text-sm text-muted">Allocate investor funds to sectors or withdraw capital back to the pool</p>
                    </div>
                </div>

                {/* Multi-sector Add/Withdraw form */}
                <Card>
                    <CardHeader>
                        <CardTitle>New Allocation / Withdrawal</CardTitle>
                        <CardDescription>
                            Fill an amount on one or MANY sectors — every filled row is applied in a
                            single transaction with the shared date and remarks below.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={handleSubmit} className="space-y-4">
                            {/* Shared fields: action + date + remarks */}
                            <div className="grid sm:grid-cols-3 gap-4">
                                <div className="space-y-2">
                                    <Label>Action *</Label>
                                    <div className="grid grid-cols-2 gap-2">
                                        <button
                                            type="button"
                                            onClick={() => setType("add")}
                                            className={cn(
                                                "flex items-center justify-center gap-2 p-2.5 rounded-lg border-2 text-sm font-medium transition-all",
                                                type === "add"
                                                    ? "border-success bg-success-soft text-success"
                                                    : "border-border hover:border-success/40",
                                            )}
                                        >
                                            <ArrowUpCircle className="size-4" /> Add (Allocate)
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setType("withdraw")}
                                            className={cn(
                                                "flex items-center justify-center gap-2 p-2.5 rounded-lg border-2 text-sm font-medium transition-all",
                                                type === "withdraw"
                                                    ? "border-danger bg-danger-soft text-danger"
                                                    : "border-border hover:border-danger/40",
                                            )}
                                        >
                                            <ArrowDownCircle className="size-4" /> Withdraw
                                        </button>
                                    </div>
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="transaction_date">Date *</Label>
                                    <Input
                                        id="transaction_date"
                                        type="date"
                                        value={transactionDate}
                                        onChange={(e) => setTransactionDate(e.target.value)}
                                        className="font-num"
                                        required
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="remarks">Remarks</Label>
                                    <Input
                                        id="remarks"
                                        type="text"
                                        placeholder="e.g. January allocation"
                                        value={remarks}
                                        onChange={(e) => setRemarks(e.target.value)}
                                    />
                                </div>
                            </div>

                            {/* Per-sector grid — the Sector Profit entry pattern */}
                            <div className="rounded-lg border border-border overflow-x-auto">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead className="w-10 text-center">Sl</TableHead>
                                            <TableHead>Sector</TableHead>
                                            <TableHead className="text-right">Current Balance</TableHead>
                                            <TableHead className="text-right min-w-[130px]">Amount (BDT)</TableHead>
                                            <TableHead className="text-right">After Transaction</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {sectors.length === 0 ? (
                                            <TableRow>
                                                <TableCell colSpan={5} className="text-center py-8 text-muted">
                                                    <AlertCircle className="size-8 mx-auto mb-2" />
                                                    No active sectors. Create a sector first.
                                                </TableCell>
                                            </TableRow>
                                        ) : (
                                            sectors.map((s, index) => {
                                                const amount = parseFloat(amounts[s.id] ?? "") || 0;
                                                const after = amount > 0
                                                    ? (type === "add" ? s.balance + amount : s.balance - amount)
                                                    : null;
                                                return (
                                                    <TableRow key={s.id}>
                                                        <TableCell className="text-center font-num text-muted">{index + 1}</TableCell>
                                                        <TableCell className="font-medium">{s.name}</TableCell>
                                                        <TableCell className="text-right font-num">{formatBDT(s.balance)}</TableCell>
                                                        <TableCell className="p-2">
                                                            <Input
                                                                type="number"
                                                                step="0.01"
                                                                min="0"
                                                                value={amounts[s.id] ?? ""}
                                                                onChange={(e) => setAmount(s.id, e.target.value)}
                                                                placeholder="0"
                                                                className="text-right font-num border-0 focus-visible:ring-2 focus-visible:ring-primary h-9"
                                                                aria-label={`Amount for ${s.name}`}
                                                            />
                                                        </TableCell>
                                                        <TableCell className={cn(
                                                            "text-right font-num font-medium",
                                                            after === null
                                                                ? "text-muted"
                                                                : after >= 0 ? "text-success" : "text-danger",
                                                        )}>
                                                            {after === null ? "—" : formatBDT(after)}
                                                        </TableCell>
                                                    </TableRow>
                                                );
                                            })
                                        )}
                                    </TableBody>
                                </Table>
                            </div>

                            {/* Footer: batch summary + submit */}
                            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                                <p className="text-sm text-muted">
                                    {filledRows.length === 0
                                        ? "Fill an amount on one or more sectors above."
                                        : <>
                                            <span className="font-medium text-foreground">{filledRows.length}</span>
                                            {" sector" + (filledRows.length === 1 ? "" : "s") + " selected · "}
                                            <span className="font-num font-semibold text-foreground">{formatBDT(totalAmount)}</span>
                                        </>}
                                </p>
                                <Button type="submit" disabled={processing || filledRows.length === 0}>
                                    {processing ? (
                                        <>
                                            <span className="size-4 rounded-full border-2 border-white/30 border-t-white animate-spin" />
                                            Recording…
                                        </>
                                    ) : type === "add" ? (
                                        <>
                                            <ArrowUpCircle className="size-4" />
                                            Allocate to {filledRows.length === 1 ? "Sector" : `${filledRows.length} Sectors`}
                                        </>
                                    ) : (
                                        <>
                                            <ArrowDownCircle className="size-4" />
                                            Withdraw from {filledRows.length === 1 ? "Sector" : `${filledRows.length} Sectors`}
                                        </>
                                    )}
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                {/* Filters */}
                <Card>
                    <CardContent className="p-4">
                        <div className="flex flex-wrap items-center gap-4">
                            <div className="flex items-center gap-3">
                                <Search className="size-4 text-muted" />
                                <span className="text-sm font-medium">Filter:</span>
                            </div>
                            <Select value={sectorFilter} onValueChange={setSectorFilter}>
                                <SelectTrigger className="w-48"><SelectValue placeholder="All sectors" /></SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">All sectors</SelectItem>
                                    {sectors.map((s) => (
                                        <SelectItem key={s.id} value={String(s.id)}>{s.name}</SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <Select value={typeFilter} onValueChange={setTypeFilter}>
                                <SelectTrigger className="w-36"><SelectValue /></SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">All types</SelectItem>
                                    <SelectItem value="add">Add only</SelectItem>
                                    <SelectItem value="withdraw">Withdraw only</SelectItem>
                                </SelectContent>
                            </Select>
                            <Button variant="outline" size="sm" onClick={applyFilter}>Apply</Button>
                        </div>
                    </CardContent>
                </Card>

                {/* Transactions table */}
                <Card>
                    <CardHeader>
                        <CardTitle>Transaction History</CardTitle>
                        <CardDescription>
                            {transactions.total} total transactions
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="p-0">
                        <div className="overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Date</TableHead>
                                        <TableHead>Sector</TableHead>
                                        <TableHead>Type</TableHead>
                                        <TableHead className="text-right">Amount</TableHead>
                                        <TableHead>Remarks</TableHead>
                                        <TableHead>By</TableHead>
                                        <TableHead className="text-right">Actions</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {transactions.data.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={7} className="text-center py-8 text-muted">
                                                <AlertCircle className="size-8 mx-auto mb-2" />
                                                No sector investments yet. Use the form above to allocate funds.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        transactions.data.map((t) => (
                                            <TableRow key={t.id}>
                                                <TableCell className="font-num">{t.transaction_date}</TableCell>
                                                <TableCell className="font-medium">{t.sector_name}</TableCell>
                                                <TableCell>
                                                    {t.type === "add" ? (
                                                        <Badge variant="success"><ArrowUpCircle className="size-3" /> Add</Badge>
                                                    ) : (
                                                        <Badge variant="danger"><ArrowDownCircle className="size-3" /> Withdraw</Badge>
                                                    )}
                                                </TableCell>
                                                <TableCell className={cn("text-right font-num font-medium", t.type === "add" ? "text-success" : "text-danger")}>
                                                    {t.type === "add" ? "+" : "-"}{formatBDT(t.amount, false)}
                                                </TableCell>
                                                <TableCell className="text-muted">{t.remarks ?? "—"}</TableCell>
                                                <TableCell className="text-muted">{t.created_by}</TableCell>
                                                <TableCell className="text-right">
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        onClick={() => handleDelete(t.id)}
                                                        className="text-danger hover:text-danger"
                                                    >
                                                        <Trash2 className="size-4" />
                                                    </Button>
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                        </div>

                        {/* Pagination */}
                        {transactions.last_page > 1 && (
                            <div className="flex items-center justify-between px-4 py-3 border-t border-border">
                                <p className="text-sm text-muted">
                                    Showing {transactions.from}–{transactions.to} of {transactions.total}
                                </p>
                                <div className="flex items-center gap-1">
                                    {transactions.links.map((link, i) => (
                                        <Link
                                            key={i}
                                            href={link.url || "#"}
                                            className={cn(
                                                "px-3 py-1.5 text-sm rounded-md border transition-colors",
                                                link.active
                                                    ? "bg-primary text-primary-foreground border-primary"
                                                    : "border-border hover:bg-surface-2",
                                                !link.url && "opacity-50 pointer-events-none"
                                            )}
                                            dangerouslySetInnerHTML={{ __html: link.label }}
                                        />
                                    ))}
                                </div>
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div></PageTransition>
        </AuthenticatedLayout>
    );
}
