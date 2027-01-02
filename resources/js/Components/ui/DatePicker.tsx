import * as React from "react";
import { CalendarDays, ChevronLeft, ChevronRight } from "lucide-react";
import { Popover, PopoverContent, PopoverTrigger } from "./Popover";
import { Button } from "./Button";
import { cn } from "@/lib/utils";

const MONTHS = [
    "January", "February", "March", "April", "May", "June",
    "July", "August", "September", "October", "November", "December",
];

const WEEKDAYS = ["Su", "Mo", "Tu", "We", "Th", "Fr", "Sa"];

const pad2 = (n: number) => String(n).padStart(2, "0");

interface DatePickerProps {
    id?: string;
    /** "YYYY-MM-DD"; "" = nothing selected. */
    value: string;
    onChange: (value: string) => void;
    placeholder?: string;
    disabled?: boolean;
    className?: string;
}

/** Days in the 1-based month. */
const daysInMonth = (year: number, month: number) => new Date(year, month, 0).getDate();

/** Weekday (0=Sunday) of the month's first day. */
const firstWeekday = (year: number, month: number) => new Date(year, month - 1, 1).getDay();

/**
 * Calendar date picker — the trigger shows the selected date; the popover
 * opens a month-navigable calendar grid (with a Today shortcut). Emits
 * "YYYY-MM-DD".
 */
export function DatePicker({
    id,
    value,
    onChange,
    placeholder = "Select date…",
    disabled = false,
    className,
}: DatePickerProps) {
    const [open, setOpen] = React.useState(false);

    const selected = value
        ? { y: Number(value.slice(0, 4)), m: Number(value.slice(5, 7)), d: Number(value.slice(8, 10)) }
        : null;

    // The month currently browsed in the calendar; re-syncs to the selection on open.
    const [view, setView] = React.useState(() => {
        const now = new Date();
        return selected ?? { y: now.getFullYear(), m: now.getMonth() + 1 };
    });

    React.useEffect(() => {
        if (open) {
            const now = new Date();
            setView(selected ?? { y: now.getFullYear(), m: now.getMonth() + 1 });
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const today = new Date();
    const todayStr = `${today.getFullYear()}-${pad2(today.getMonth() + 1)}-${pad2(today.getDate())}`;

    const shiftMonth = (delta: number) => {
        setView((v) => {
            const m = v.m + delta;
            if (m < 1) return { y: v.y - 1, m: 12 };
            if (m > 12) return { y: v.y + 1, m: 1 };
            return { ...v, m };
        });
    };

    // Calendar cells for the browsed month: null = leading blank.
    const total = daysInMonth(view.y, view.m);
    const lead = firstWeekday(view.y, view.m);
    const cells: (number | null)[] = [
        ...Array.from({ length: lead }, () => null),
        ...Array.from({ length: total }, (_, i) => i + 1),
    ];
    // Pad the final week row so the grid renders evenly.
    while (cells.length % 7 !== 0) cells.push(null);

    const label = selected
        ? `${pad2(selected.d)} ${MONTHS[selected.m - 1]} ${selected.y}`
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
                {/* Month navigation header */}
                <div className="flex items-center justify-between pb-2">
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className="size-8"
                        aria-label="Previous month"
                        onClick={() => shiftMonth(-1)}
                    >
                        <ChevronLeft className="size-4" />
                    </Button>
                    <span className="text-sm font-medium">
                        {MONTHS[view.m - 1]}, {view.y}
                    </span>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className="size-8"
                        aria-label="Next month"
                        onClick={() => shiftMonth(1)}
                    >
                        <ChevronRight className="size-4" />
                    </Button>
                </div>

                {/* Weekday header */}
                <div className="grid grid-cols-7">
                    {WEEKDAYS.map((d) => (
                        <div key={d} className="size-8 text-center text-xs font-medium text-muted leading-8">
                            {d}
                        </div>
                    ))}
                </div>

                {/* Day grid */}
                <div className="grid grid-cols-7">
                    {cells.map((day, i) => {
                        if (day === null) return <div key={`blank-${i}`} className="size-8" />;

                        const cellStr = `${view.y}-${pad2(view.m)}-${pad2(day)}`;
                        const isSelected = cellStr === value;
                        const isToday = cellStr === todayStr;

                        return (
                            <button
                                key={cellStr}
                                type="button"
                                onClick={() => {
                                    onChange(cellStr);
                                    setOpen(false);
                                }}
                                className={cn(
                                    "size-8 rounded-md text-sm font-num transition-colors",
                                    isSelected
                                        ? "bg-primary text-primary-foreground font-semibold"
                                        : "hover:bg-surface-2 text-foreground",
                                    !isSelected && isToday && "ring-1 ring-primary text-primary",
                                )}
                            >
                                {day}
                            </button>
                        );
                    })}
                </div>

                {/* Today shortcut */}
                <div className="pt-2 border-t border-border mt-2">
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        className="w-full text-xs"
                        onClick={() => {
                            onChange(todayStr);
                            setOpen(false);
                        }}
                    >
                        Today
                    </Button>
                </div>
            </PopoverContent>
        </Popover>
    );
}
