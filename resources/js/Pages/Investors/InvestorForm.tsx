import { Link } from "@inertiajs/react";
import { route } from "ziggy-js";
import {
    Card, CardContent, CardDescription, CardHeader, CardTitle,
    Button, Input, Label, Textarea,
} from "@/Components/ui";
import { Save, X, UserPlus, Pencil } from "lucide-react";
import { cn } from "@/lib/utils";
import { toast } from "sonner";

interface InvestorFormData {
    /** Create mode only — the ID is permanent after creation. */
    investor_code?: string;
    name: string;
    reference: string;
    mobile: string;
    address: string;
    deed_ratio: string;
    start_profit_month: string;
    end_profit_month: string;
    status: string;
}

interface InvestorFormProps {
    mode: "create" | "edit";
    investorId?: number;
    investorCode?: string;
    nextCode?: string;
    data: InvestorFormData;
    setData: (key: string, value: string) => void;
    submit: (url: string) => void;
    processing: boolean;
    errors: Record<string, string>;
}

// Frequently used tiers — still one-click selectable, but any value 1–100
// can be set by dragging the slider below.
const QUICK_TIERS = [100, 80, 60] as const;

const STATUSES = [
    { value: "active", label: "Active", tone: "success" },
    { value: "inactive", label: "Inactive", tone: "warning" },
    { value: "closed", label: "Closed", tone: "danger" },
] as const;

export function InvestorForm({ mode, investorId, investorCode, nextCode, data, setData, submit, processing, errors }: InvestorFormProps) {
    const ratio = Number(data.deed_ratio) || 1;

    const setExactRatio = (raw: string) => {
        if (raw === "") {
            setData("deed_ratio", "");
            return;
        }
        const n = Number(raw);
        if (!Number.isNaN(n)) {
            setData("deed_ratio", String(Math.min(100, Math.max(1, Math.round(n)))));
        }
    };

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        if (mode === "create") {
            submit(route("investors.store"));
        } else if (investorId) {
            submit(route("investors.update", investorId));
        }
    };

    const fieldError = (field: string) => errors[field];

    return (
        <div className="max-w-3xl mx-auto space-y-6">
            {/* Header */}
            <div className="flex items-center gap-3">
                <div className="size-10 rounded-xl bg-primary-soft flex items-center justify-center">
                    {mode === "create"
                        ? <UserPlus className="size-5 text-primary" />
                        : <Pencil className="size-5 text-primary" />}
                </div>
                <div>
                    <h1 className="font-display text-2xl font-bold tracking-tight">
                        {mode === "create" ? "New Investor" : `Edit ${data.name}`}
                    </h1>
                    <p className="text-sm text-muted">
                        {mode === "create"
                            ? "Add a new investor to the Mudaraba pool"
                            : "Update investor details"}
                    </p>
                </div>
            </div>

            <form onSubmit={handleSubmit} className="space-y-6">
                {/* Basic info */}
                <Card>
                    <CardHeader>
                        <CardTitle>Basic Information</CardTitle>
                        <CardDescription>The investor's identity and contact details.</CardDescription>
                    </CardHeader>
                    <CardContent className="grid sm:grid-cols-2 gap-4">
                        <div className="space-y-2 sm:col-span-2">
                            <Label htmlFor="investor_code">Investor ID *</Label>
                            {mode === "edit" ? (
                                <>
                                    <Input
                                        id="investor_code"
                                        value={String(investorCode ?? "")}
                                        readOnly
                                        aria-readonly="true"
                                        className="font-num bg-muted max-w-48"
                                    />
                                    <p className="text-xs text-muted">
                                        The ID is permanent — it is how the investor is matched in Excel imports and reports.
                                    </p>
                                </>
                            ) : (
                                <>
                                    <Input
                                        id="investor_code"
                                        value={data.investor_code ?? ""}
                                        onChange={(e) => setData("investor_code", e.target.value)}
                                        placeholder={`Auto: ${nextCode ?? "i01"}`}
                                        className="font-num max-w-48"
                                        aria-invalid={!!fieldError("investor_code")}
                                    />
                                    <p className="text-xs text-muted">
                                        Format <span className="font-num">i01, i02, i03…</span> — each ID must be unique.
                                        Leave blank to auto-assign <span className="font-num text-foreground">{nextCode ?? "i01"}</span>,
                                        or type your own ID if needed.
                                    </p>
                                    {fieldError("investor_code") && <p className="text-xs text-danger">{fieldError("investor_code")}</p>}
                                </>
                            )}
                        </div>
                        <div className="space-y-2 sm:col-span-2">
                            <Label htmlFor="name">Full Name *</Label>
                            <Input
                                id="name"
                                value={data.name}
                                onChange={(e) => setData("name", e.target.value)}
                                placeholder="e.g. Kazi Afzal Noor"
                                aria-invalid={!!fieldError("name")}
                            />
                            {fieldError("name") && <p className="text-xs text-danger">{fieldError("name")}</p>}
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="reference">Reference</Label>
                            <Input
                                id="reference"
                                value={data.reference}
                                onChange={(e) => setData("reference", e.target.value)}
                                placeholder="e.g. MD, German, Family"
                            />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="mobile">Mobile *</Label>
                            <Input
                                id="mobile"
                                value={data.mobile}
                                onChange={(e) => setData("mobile", e.target.value)}
                                placeholder="01XXXXXXXXX"
                                className="font-num"
                                required
                                aria-invalid={!!fieldError("mobile")}
                            />
                            {fieldError("mobile") && <p className="text-xs text-danger">{fieldError("mobile")}</p>}
                        </div>
                        <div className="space-y-2 sm:col-span-2">
                            <Label htmlFor="address">Address</Label>
                            <Textarea
                                id="address"
                                value={data.address}
                                onChange={(e) => setData("address", e.target.value)}
                                placeholder="Optional address notes…"
                                rows={2}
                            />
                        </div>
                    </CardContent>
                </Card>

                {/* Deed tier (volume-style drag slider) */}
                <Card>
                    <CardHeader>
                        <CardTitle>Deed Tier (Profit Margin) *</CardTitle>
                        <CardDescription>
                            Drag the slider to fix this investor's profit margin — any tier from 1% to 100%.
                            100% means full proportional share; the remainder accrues to the M/Y.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-6">
                        <div className="flex flex-col sm:flex-row sm:items-center gap-6">
                            {/* Live readout */}
                            <div className="flex items-baseline gap-1 rounded-xl border-2 border-primary bg-primary-soft px-5 py-3 shrink-0">
                                <span className="font-display font-num text-5xl font-bold text-primary">{ratio}</span>
                                <span className="text-lg font-semibold text-primary">%</span>
                            </div>

                            {/* Volume-style drag slider */}
                            <div className="flex-1 space-y-2.5 min-w-0">
                                <input
                                    id="deed_ratio"
                                    type="range"
                                    min={1}
                                    max={100}
                                    step={1}
                                    value={ratio}
                                    onChange={(e) => setData("deed_ratio", e.target.value)}
                                    className="tier-slider"
                                    style={{ "--fill": `${((ratio - 1) / 99) * 100}%` } as React.CSSProperties}
                                    aria-label="Deed tier profit margin percentage"
                                />
                                <div className="flex justify-between text-xs text-muted font-num">
                                    {[1, 25, 50, 75, 100].map((t) => (
                                        <span key={t}>{t}</span>
                                    ))}
                                </div>
                            </div>

                            {/* Exact entry for precise margins */}
                            <div className="space-y-2 shrink-0">
                                <Label htmlFor="deed_ratio_input" className="text-xs text-muted">Exact %</Label>
                                <Input
                                    id="deed_ratio_input"
                                    type="number"
                                    min={1}
                                    max={100}
                                    value={data.deed_ratio}
                                    onChange={(e) => setExactRatio(e.target.value)}
                                    className="w-24 text-center font-num"
                                />
                            </div>
                        </div>

                        {/* Quick picks for the classic tiers */}
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="text-xs text-muted mr-1">Quick pick:</span>
                            {QUICK_TIERS.map((t) => (
                                <button
                                    key={t}
                                    type="button"
                                    onClick={() => setData("deed_ratio", String(t))}
                                    className={cn(
                                        "px-4 py-1.5 rounded-full border text-sm font-medium transition-all font-num",
                                        data.deed_ratio === String(t)
                                            ? "border-primary bg-primary-soft text-primary"
                                            : "border-border hover:border-primary/40 hover:bg-surface-2",
                                    )}
                                >
                                    {t}%
                                </button>
                            ))}
                        </div>

                        <p className="text-sm text-muted">
                            Investor receives <span className="font-semibold text-foreground font-num">{ratio}%</span> of
                            their proportional share; the remaining{" "}
                            <span className="font-semibold text-foreground font-num">{100 - ratio}%</span> accrues to the M/Y.
                        </p>

                        {fieldError("deed_ratio") && <p className="text-xs text-danger">{fieldError("deed_ratio")}</p>}
                    </CardContent>
                </Card>

                {/* Profit month window + status */}
                <Card>
                    <CardHeader>
                        <CardTitle>Profit Window & Status</CardTitle>
                        <CardDescription>
                            When the investor starts/stops earning profit, and their current account status.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="grid sm:grid-cols-2 gap-4">
                        <div className="space-y-2">
                            <Label htmlFor="start_profit_month">Start Profit Month</Label>
                            <Input
                                id="start_profit_month"
                                type="date"
                                value={data.start_profit_month}
                                onChange={(e) => setData("start_profit_month", e.target.value)}
                                className="font-num"
                            />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="end_profit_month">End Profit Month</Label>
                            <Input
                                id="end_profit_month"
                                type="date"
                                value={data.end_profit_month}
                                onChange={(e) => setData("end_profit_month", e.target.value)}
                                className="font-num"
                            />
                            {fieldError("end_profit_month") && <p className="text-xs text-danger">{fieldError("end_profit_month")}</p>}
                        </div>
                        <div className="space-y-2 sm:col-span-2">
                            <Label>Status *</Label>
                            <div className="grid grid-cols-3 gap-2">
                                {STATUSES.map((s) => (
                                    <button
                                        key={s.value}
                                        type="button"
                                        onClick={() => setData("status", s.value)}
                                        className={cn(
                                            "p-3 rounded-lg border-2 text-sm font-medium transition-all",
                                            data.status === s.value
                                                ? "border-primary bg-primary-soft text-primary"
                                                : "border-border hover:border-primary/40",
                                        )}
                                    >
                                        {s.label}
                                    </button>
                                ))}
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {/* Actions */}
                <div className="flex items-center justify-end gap-3">
                    <Link href={route("investors.index")}>
                        <Button variant="outline" type="button">
                            <X className="size-4" /> Cancel
                        </Button>
                    </Link>
                    <Button type="submit" disabled={processing}>
                        {processing ? (
                            <>
                                <span className="size-4 rounded-full border-2 border-white/30 border-t-white animate-spin" />
                                {mode === "create" ? "Creating…" : "Saving…"}
                            </>
                        ) : (
                            <>
                                <Save className="size-4" />
                                {mode === "create" ? "Create Investor" : "Save Changes"}
                            </>
                        )}
                    </Button>
                </div>
            </form>
        </div>
    );
}
