import { ChevronDown, FileSpreadsheet } from 'lucide-react';

import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { exportExcel as monthlyExportExcel } from '@/routes/inventory-movements/monthly';

export type MonthOption = { value: string; label: string };

/** Descarga el movimiento de MP de un mes: compras y salidas de cada una, para contabilidad. */
export function MonthlyMovementMenu({ months }: { months: MonthOption[] }) {
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="outline">
                    <FileSpreadsheet className="size-4" />
                    Movimiento del mes
                    <ChevronDown className="size-4" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuLabel>Descargar en Excel</DropdownMenuLabel>
                {months.map((month) => (
                    <DropdownMenuItem key={month.value} asChild>
                        <a
                            href={
                                monthlyExportExcel({
                                    query: { month: month.value },
                                }).url
                            }
                        >
                            {month.label}
                        </a>
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
