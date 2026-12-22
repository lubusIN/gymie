<?php

namespace App\Support\Invoices;

use App\Models\Invoice;
use Barryvdh\DomPDF\Facade\Pdf;
use DOMElement;
use Illuminate\Support\Facades\File;

/**
 * Render invoice PDFs for both UI download/preview and email attachments.
 *
 * This is the single source of truth for PDF output to ensure:
 * - consistent layout
 * - consistent missing-data guardrails
 * - consistent DomPDF font-cache directory handling
 */
final class InvoicePdfRenderer
{
    private const DEFAULT_NOTES_MARGIN_TOP_PT = 18.0;

    private const NOTES_FOOTER_GAP_PT = 24.0;

    /**
     * Render an invoice to PDF bytes.
     *
     * @throws InvoiceDocumentNotRenderable
     */
    public function render(Invoice $invoice): string
    {
        $this->ensureDompdfFontCacheDirectoryExists();

        $data = InvoiceDocument::viewData($invoice);

        if ($data['missing'] !== []) {
            throw new InvoiceDocumentNotRenderable($data);
        }

        if (! filled($data['invoice']->discount_note)) {
            return Pdf::loadView('invoices.document', $data)
                ->setPaper('a4')
                ->output();
        }

        $notesMarginTop = $this->calculateNotesMarginTop($data);

        if ($notesMarginTop === self::DEFAULT_NOTES_MARGIN_TOP_PT) {
            return Pdf::loadView('invoices.document', $data)
                ->setPaper('a4')
                ->output();
        }

        return Pdf::loadView('invoices.document', [
            ...$data,
            'notes_margin_top' => $notesMarginTop,
        ])
            ->setPaper('a4')
            ->output();
    }

    /**
     * Measure rendered DomPDF coordinates so Notes sits 24pt above the footer
     * when sufficient single-page space is available, while preserving natural
     * flow for longer invoices or notes.
     *
     * @param  array<string, mixed>  $data
     */
    private function calculateNotesMarginTop(array $data): float
    {
        $pdf = Pdf::loadView('invoices.document', [
            ...$data,
            'notes_margin_top' => self::DEFAULT_NOTES_MARGIN_TOP_PT,
        ])->setPaper('a4');

        $dompdf = $pdf->getDomPDF();
        $totalsBottom = null;
        $notesHeight = null;
        $footerTop = null;

        $dompdf->setCallbacks([
            'measure_notes_layout' => [
                'event' => 'end_frame',
                'f' => static function ($frame) use (&$totalsBottom, &$notesHeight, &$footerTop): void {
                    $node = $frame->get_node();

                    if (! $node instanceof DOMElement || ! $node->hasAttribute('class')) {
                        return;
                    }

                    $classes = preg_split('/\s+/', trim($node->getAttribute('class'))) ?: [];
                    $box = $frame->get_border_box();

                    if (in_array('totals', $classes, true)) {
                        $totalsBottom = (float) $box['y'] + (float) $box['h'];
                    } elseif (in_array('notes-section', $classes, true)) {
                        $notesHeight = (float) $box['h'];
                    } elseif (in_array('footer', $classes, true)) {
                        $footerTop = (float) $box['y'];
                    }
                },
            ],
        ]);

        $pdf->render();

        if ($dompdf->getCanvas()->get_page_count() !== 1) {
            return self::DEFAULT_NOTES_MARGIN_TOP_PT;
        }

        if ($totalsBottom === null || $notesHeight === null || $footerTop === null) {
            return self::DEFAULT_NOTES_MARGIN_TOP_PT;
        }

        $desiredNotesTop = $footerTop - self::NOTES_FOOTER_GAP_PT - $notesHeight;
        $marginTop = round($desiredNotesTop - $totalsBottom, 2);

        return max(self::DEFAULT_NOTES_MARGIN_TOP_PT, $marginTop);
    }

    /**
     * Ensure DomPDF can write generated font metric files.
     */
    private function ensureDompdfFontCacheDirectoryExists(): void
    {
        File::ensureDirectoryExists(storage_path('fonts'));
    }
}
