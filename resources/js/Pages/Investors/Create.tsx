import { Head, useForm } from "@inertiajs/react";
import { AuthenticatedLayout } from "@/Components/layout";
import { InvestorForm } from "./InvestorForm";
import { UserPlus } from "lucide-react";

interface Props {
    nextCode: string;
}

export default function InvestorCreate({ nextCode }: Props) {
    const { data, setData, post, processing, errors } = useForm({
        investor_code: "",
        name: "",
        reference: "",
        mobile: "",
        address: "",
        // Default deed tier: 1% — the minimum margin; drag or quick-pick for higher tiers.
        deed_ratio: "1",
        start_profit_month: "",
        end_profit_month: "",
        status: "active",
    });

    return (
        <AuthenticatedLayout title="New Investor">
            <Head title="New Investor" />
            <InvestorForm
                mode="create"
                nextCode={nextCode}
                data={data}
                setData={setData}
                submit={(url) => post(url, { preserveScroll: true })}
                processing={processing}
                errors={errors}
            />
        </AuthenticatedLayout>
    );
}
