import { ChevronLeft, ChevronRight } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';

export function TablePagination({
    summary,
    currentPage,
    lastPage,
    onPageChange,
}: {
    summary: ReactNode;
    currentPage: number;
    lastPage: number;
    onPageChange: (page: number) => void;
}) {
    return (
        <div className="flex flex-wrap items-center justify-between gap-3 border-t px-6 py-3 text-sm text-muted-foreground">
            <span className="tabular-nums">
                {summary} · page {currentPage} of {lastPage}
            </span>
            <span className="flex gap-2">
                <Button
                    variant="outline"
                    size="sm"
                    disabled={currentPage <= 1}
                    onClick={() => onPageChange(currentPage - 1)}
                >
                    <ChevronLeft /> Previous
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    disabled={currentPage >= lastPage}
                    onClick={() => onPageChange(currentPage + 1)}
                >
                    Next <ChevronRight />
                </Button>
            </span>
        </div>
    );
}
