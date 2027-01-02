import * as React from "react";
import { CalendarDays, ChevronLeft, ChevronRight } from "lucide-react";
import { Popover, PopoverContent, PopoverTrigger } from "./Popover";
import { Button } from "./Button";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "./Select";
import { cn } from "@/lib/utils";

const MONTHS = [
    "January", "February", "March", "April", "May", "June",
    "July", "August", "September", "October", "November", "December",
];

const pad2 = (n: number) => String(n).padStart(2, "0");

interface MonthPickerProps {
    id?: string;
    /** "YYYY-MM-01" (the app's transaction-month format); "" = nothing selected. */
    value: string;
    onChange: (value: string) => void;
    placeholder?: string;
    disabled?: boolean;
    className?: string;
}

/**
 * Month/Year dropdown picker — trigger shows "January, 2027"; the popover
 * offers a year dropdown (plus ‹ › stepping) and a 12-month button grid.
 * Emits the app's canonical month format "YYYY-MM-01".
 */
export function MonthPicker({
    id,
    value,
    onChange,
    placeholder = "Select month…",
    disabled = false,
    className,
}: MonthPickerProps) {
    const [open, setOpen] = React.useState(false);

    const selected = value
        ? { year: Number(value.slice(0, 4)), month: Number(value.slice(5, 7)) }
        : null;

    // The year currently browsed in the popover; re-syncs to the selection on open.
    const [viewYear, setViewYear] = React.useState(selected?.year ?? new Date().getFullYear());

    React.useEffect(() => {
        if (open) setViewYear(selected?.year ?? new Date().getFullYear());
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const currentYear = new Date().getFullYear();
    // A sensible jump-to range around today (6 back / 2 forward).
    const years = Array.from({ length: 9 }, (_, i) => currentYear - 6 + i);

    const label = selected
        ? `${MONTHS[selected.month - 1]}, ${selected.year}`
        : null;

    return (
        <Popover open={open} onOpenChange={setOpen}>
            <PopoverTrigger asChild>
                <button
                    type="button"
                    id={id}
                    disabled={disabled}
                    className={cn(
                        "flex h-10 w-full items-center justify-between gap-2 rounded-md border border-border bg-background px-3 py-2 text-sm",
                        "focus:outline-none focus:ring-2 focus:ring-primary",
                        "disabled:cursor-not-allowed disabled:opacity-50 transition-colors",
                        !label && "text-muted-foreground/60",
                        className,
                    )}
                >
                    <span className="flex items-center gap-2 truncate text-left">
                        <CalendarDays className="size-4 shrink-0 opacity-60" />
                        {label ?? placeholder}
                    </span>
                    <ChevronRight className="size-4 shrink-0 opacity-50 rotate-90" />
                </button>
            </PopoverTrigger>
            <PopoverContent className="w-auto p-3" align="start">
                {/* Year navigation: step buttons + a direct year dropdown */}
                <div className="flex items-center justify-between gap-2 pb-3">
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className="size-8"
                        aria-label="Previous year"
                        onClick={() => setViewYear((y) => y - 1)}
                    >
                        <ChevronLeft className="size-4" />
                    </Button>
                    <Select value={String(viewYear)} onValueChange={(v) => setViewYear(Number(v))}>
                        <SelectTrigger className="h-8 w-[6.5rem] font-num" aria-label="Year">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {years.map((y) => (
                                <SelectItem key={y} value={String(y)}>{y}</SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className="size-8"
                        aria-label="Next year"
                        onClick={() => setViewYear((y) => y + 1)}
                    >
                        <ChevronRight className="size-4" />
                    </Button>
                </div>

                {/* Month grid */}
                <div className="grid grid-cols-4 gap-1">
                    {MONTHS.map((month, i) => {
                        const isSelected = selected?.year === viewYear && selected?.month === i + 1;
                        return (
                            <button
                                key={month}
                                type="button"
                                onClick={() => {
                                    onChange(`${viewYear}-${pad2(i + 1)}-01`);
                                    setOpen(false);
                                }}
                                className={cn(
                                    "h-8 rounded-md text-xs font-medium transition-colors",
                                    isSelected
                                        ? "bg-primary text-primary-foreground"
                                        : "hover:bg-surface-2 text-foreground",
                                )}
                            >
                                {month.slice(0, 3)}
                            </button>
                        );
                    })}
                </div>
            </PopoverContent>
        </Popover>
    );
}
