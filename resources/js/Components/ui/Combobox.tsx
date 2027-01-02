import * as React from "react";
import { Command as CommandPrimitive } from "cmdk";
import { Check, ChevronsUpDown, Search } from "lucide-react";
import { Popover, PopoverContent, PopoverTrigger } from "./Popover";
import { cn } from "@/lib/utils";

export interface ComboboxOption {
    value: string;
    label: string;
    /** Secondary text shown next to the label and included in the search (e.g. reference). */
    hint?: string;
}

interface ComboboxProps {
    id?: string;
    options: ComboboxOption[];
    value: string;
    onChange: (value: string) => void;
    placeholder?: string;
    searchPlaceholder?: string;
    emptyText?: string;
    /** Render a leading item that clears the selection (e.g. "All investors"). */
    clearable?: boolean;
    clearLabel?: string;
    className?: string;
    disabled?: boolean;
}

const itemClass = cn(
    "relative flex w-full cursor-pointer select-none items-center gap-2 rounded-sm px-2 py-2 text-sm outline-none",
    "data-[selected=true]:bg-surface-2 data-[disabled=true]:pointer-events-none data-[disabled=true]:opacity-50",
);

/**
 * Searchable single-select dropdown (shadcn-style combobox built on cmdk).
 * Used where a plain Select would be unusable because of long option lists
 * (e.g. the investor picker on the investment transactions page).
 */
export function Combobox({
    id,
    options,
    value,
    onChange,
    placeholder = "Select…",
    searchPlaceholder = "Search…",
    emptyText = "No results found.",
    clearable = false,
    clearLabel = "All",
    className,
    disabled = false,
}: ComboboxProps) {
    const [open, setOpen] = React.useState(false);
    const [search, setSearch] = React.useState("");

    const selected = options.find((o) => o.value === value);

    // Drop the search text when the dropdown closes so the next open starts fresh.
    React.useEffect(() => {
        if (!open) setSearch("");
    }, [open]);

    return (
        <Popover open={open} onOpenChange={setOpen}>
            <PopoverTrigger asChild>
                <button
                    type="button"
                    id={id}
                    role="combobox"
                    aria-expanded={open}
                    disabled={disabled}
                    className={cn(
                        "flex h-10 w-full items-center justify-between gap-2 rounded-md border border-border bg-background px-3 py-2 text-sm",
                        "focus:outline-none focus:ring-2 focus:ring-primary",
                        "disabled:cursor-not-allowed disabled:opacity-50 transition-colors",
                        className,
                    )}
                >
                    <span className={cn("truncate text-left", !selected && "text-muted-foreground/60")}>
                        {selected ? selected.label : placeholder}
                    </span>
                    <ChevronsUpDown className="size-4 shrink-0 opacity-50" />
                </button>
            </PopoverTrigger>
            <PopoverContent className="p-0 w-[var(--radix-popover-trigger-width)]" align="start">
                <CommandPrimitive loop shouldFilter>
                    <div className="flex items-center gap-2 border-b border-border px-3">
                        <Search className="size-4 shrink-0 opacity-50" />
                        <CommandPrimitive.Input
                            value={search}
                            onValueChange={setSearch}
                            placeholder={searchPlaceholder}
                            className="h-9 w-full bg-transparent text-sm outline-none placeholder:text-muted-foreground/60"
                        />
                    </div>
                    <CommandPrimitive.List className="max-h-64 overflow-y-auto p-1">
                        <CommandPrimitive.Empty className="py-6 text-center text-sm text-muted">
                            {emptyText}
                        </CommandPrimitive.Empty>
                        {clearable && (
                            <CommandPrimitive.Item
                                value={clearLabel}
                                onSelect={() => {
                                    onChange("");
                                    setOpen(false);
                                }}
                                className={itemClass}
                            >
                                <Check className={cn("size-4 shrink-0", !selected ? "opacity-100" : "opacity-0")} />
                                <span>{clearLabel}</span>
                            </CommandPrimitive.Item>
                        )}
                        {options.map((option) => (
                            <CommandPrimitive.Item
                                key={option.value}
                                // Search matches on the label + hint text, not the raw value.
                                value={`${option.label} ${option.hint ?? ""}`}
                                onSelect={() => {
                                    onChange(option.value);
                                    setOpen(false);
                                }}
                                className={itemClass}
                            >
                                <Check
                                    className={cn(
                                        "size-4 shrink-0",
                                        selected?.value === option.value ? "opacity-100" : "opacity-0",
                                    )}
                                />
                                <span className="truncate">{option.label}</span>
                                {option.hint && (
                                    <span className="ml-auto shrink-0 text-xs text-muted">({option.hint})</span>
                                )}
                            </CommandPrimitive.Item>
                        ))}
                    </CommandPrimitive.List>
                </CommandPrimitive>
            </PopoverContent>
        </Popover>
    );
}
