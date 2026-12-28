<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ in_array(app()->getLocale(), ['ar', 'fa'], true) ? 'rtl' : 'ltr' }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('app.invoices.pdf.title', ['number' => $invoice->number]) }}</title>
    @php
        /**
         * Inter font files are included locally for PDF rendering.
         *
         * DomPDF does not support WOFF2, so we ship TTF weights under `public/fonts/inter`.
         *
         * @var array<int, string> $interFilesByWeight
         */
        $interFilesByWeight = [
            400 => 'Inter-Regular.ttf',
            500 => 'Inter-Medium.ttf',
            600 => 'Inter-SemiBold.ttf',
            700 => 'Inter-Bold.ttf',
            800 => 'Inter-ExtraBold.ttf',
            900 => 'Inter-Black.ttf',
        ];
    @endphp
    <style>
        @foreach ($interFilesByWeight as $weight => $filename)
        @if (file_exists(public_path("fonts/inter/{$filename}")))
        @font-face {
            font-family: 'Inter';
            font-style: normal;
            font-weight: {{ $weight }};
            font-display: swap;
            src: url('file://{{ public_path("fonts/inter/{$filename}") }}') format('truetype');
        }
        @endif
        @endforeach

        @page {
            size: A4 portrait;
            margin: 0mm;
        }

        html,
        body {
            margin: 0;
            padding: 0;
        }

        :root {
            --header-bg: #103735;
            --accent: #0D5C5E;
            --text: #101828;
            --label: #344054;
            --muted: #475467;
            --line: #E4E7EC;
            --divider: #D0D5DD;
            --soft: #F8FAFC;
            --bg: #FFFFFF;
        }

        * {
            box-sizing: border-box;
        }

        body {
            font-family: Inter, 'DejaVu Sans', sans-serif;
            font-size: 11pt;
            line-height: 1.45;
            color: var(--text);
            background: var(--bg);
        }

        .shell {
            width: 100%;
        }

        .header {
            background: var(--header-bg);
            color: #FFFFFF;
            padding: 14pt 26pt;
        }

        .header-table {
            width: 100%;
            border-collapse: collapse;
        }

        .header-left {
            vertical-align: middle;
        }

        .header-right {
            text-align: right;
            vertical-align: middle;
            white-space: nowrap;
        }

        .invoice-title {
            margin: 0;
            font-size: 20pt;
            font-weight: 700;
            line-height: 1.15;
            color: #FFFFFF;
        }

        .invoice-meta {
            display: inline-block;
            vertical-align: middle;
            font-size: 10pt;
            font-weight: 500;
            color: #D0D5DD;
            margin-right: 8pt;
        }

        .badge {
            display: inline-block;
            vertical-align: middle;
            padding: 3pt 9pt;
            border-radius: 999px;
            font-size: 9pt;
            font-weight: 600;
            border: 1px solid rgba(255, 255, 255, 0.22);
        }

        .badge-paid {
            background: rgba(16, 185, 129, 0.22);
            color: #A7F3D0;
            border-color: rgba(110, 231, 183, 0.4);
        }

        .badge-overdue {
            background: rgba(245, 158, 11, 0.22);
            color: #FDE68A;
            border-color: rgba(252, 211, 77, 0.4);
        }

        .badge-muted {
            background: rgba(255, 255, 255, 0.12);
            color: #E2E8F0;
            border-color: rgba(226, 232, 240, 0.28);
        }

        .accent-line {
            height: 3pt;
            background: var(--accent);
        }

        .section {
            padding: 20pt 26pt 56pt 26pt;
        }

        .billing-table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }

        .billing-col-left {
            width: 50%;
            vertical-align: top;
            text-align: left;
            padding-right: 16pt;
        }

        .billing-col-right {
            width: 50%;
            vertical-align: top;
            text-align: right;
            padding-left: 16pt;
        }

        .brand-logo {
            display: block;
            max-height: 30pt;
            max-width: 140pt;
            margin-bottom: 5pt;
        }

        .label {
            font-size: 10pt;
            font-weight: 500;
            color: var(--label);
            margin: 0 0 5pt 0;
        }

        .value-title {
            font-size: 12pt;
            font-weight: 500;
            line-height: 1.35;
            color: var(--text);
            margin: 0;
        }

        .value-line {
            margin-top: 3pt;
            font-size: 10pt;
            font-weight: 400;
            color: var(--muted);
            line-height: 1.45;
            word-wrap: break-word;
        }

        .details-table {
            width: 100%;
            margin-top: 30pt;
            border-collapse: collapse;
            table-layout: fixed;
        }

        .details-col {
            width: 33.33%;
            vertical-align: top;
            text-align: left;
            padding-right: 12pt;
        }

        .details-col-center {
            width: 33.33%;
            vertical-align: top;
            text-align: center;
            padding: 0 8pt;
        }

        .details-col-right {
            width: 33.34%;
            vertical-align: top;
            text-align: right;
            padding-left: 12pt;
        }

        .meta-value {
            font-size: 11pt;
            font-weight: 500;
            line-height: 1.35;
            color: var(--text);
            margin: 0;
        }

        .items {
            width: 100%;
            margin-top: 18pt;
            border-collapse: collapse;
        }

        .items thead {
            display: table-header-group;
        }

        .items tr {
            page-break-inside: avoid;
        }

        .items th,
        .items td {
            padding: 10pt 12pt;
            text-align: left;
            vertical-align: top;
        }

        .items th {
            padding: 8pt 12pt;
            background: #F0F4F4;
            color: var(--label);
            font-size: 10pt;
            font-weight: 500;
        }

        .items td {
            border-bottom: 1px solid var(--line);
            font-size: 11pt;
            color: var(--text);
        }

        .right {
            text-align: right !important;
        }

        .money {
            font-family: 'DejaVu Sans', Inter, sans-serif;
            white-space: nowrap;
        }

        .desc-title {
            font-size: 11pt;
            font-weight: 500;
            color: var(--text);
            margin: 0;
        }

        .desc-sub {
            margin-top: 3pt;
            font-size: 10pt;
            color: var(--muted);
            line-height: 1.45;
        }

        .item-amount {
            font-size: 11pt;
            font-weight: 500;
            color: var(--text);
            white-space: nowrap;
        }

        .totals {
            width: 52%;
            margin-top: 18pt;
            margin-left: auto;
            border-collapse: collapse;
            page-break-inside: avoid;
        }

        .totals td {
            padding: 4pt 12pt 4pt 0;
            font-size: 11pt;
            font-weight: 400;
            color: var(--muted);
        }

        .totals .strong {
            color: var(--text);
            font-weight: 500;
        }

        .totals .spacer-row td {
            padding: 3pt 0;
            font-size: 0;
            line-height: 0;
        }

        .totals .total-row td {
            border-top: 1px solid var(--divider);
            padding: 8pt 12pt 0 0;
            font-size: 11pt;
            font-weight: 600;
            color: var(--text);
            vertical-align: middle;
        }

        .totals .total-row .amount {
            font-size: 16pt;
            font-weight: 700;
            line-height: 1.2;
            color: var(--accent);
        }

        .notes-section {
            background: #F5F7F7;
            padding: 12pt;
            page-break-inside: avoid;
        }

        .notes-heading {
            margin: 0 0 4pt 0;
            font-size: 10pt;
            font-weight: 500;
            color: var(--label);
        }

        .notes-body {
            margin: 0;
            font-size: 10pt;
            font-weight: 400;
            color: var(--muted);
            line-height: 1.45;
            word-wrap: break-word;
        }

        .notes-label {
            font-weight: 500;
            color: var(--text);
        }

        .footer {
            background: var(--soft);
            color: var(--muted);
            border-top: 1px solid var(--line);
            text-align: center;
            padding: 9pt 26pt;
            font-size: 10pt;
            letter-spacing: normal;
            position: fixed;
            left: 0;
            right: 0;
            bottom: 0;
        }
    </style>
</head>

<body>
    @php
    $gymName = (string) data_get($settings, 'general.gym_name', 'Gymie');
    $gymAddress = (string) data_get($settings, 'general.address', '');
    $gymRegion = collect([
        data_get($settings, 'general.city'),
        data_get($settings, 'general.state'),
        data_get($settings, 'general.zip'),
        data_get($settings, 'general.country'),
    ])->filter(fn ($part): bool => filled($part))->implode(', ');
    $gymEmail = (string) data_get($settings, 'general.gym_email', '');
    $gymContact = (string) data_get($settings, 'general.gym_contact', '');
    $nameType = (string) data_get($settings, 'invoice.name_type', 'gym_name');

    $memberRegion = collect([
        $member?->city,
        $member?->state,
        $member?->pincode,
        $member?->country,
    ])->filter(fn ($part): bool => filled($part))->implode(', ');

    $status = $invoice->status?->value ?? (string) $invoice->status;
    $statusLabel = $invoice->getDisplayStatusLabel();
    $statusBadgeClass = match ($status) {
        'paid' => 'badge-paid',
        'overdue' => 'badge-overdue',
        default => 'badge-muted',
    };

    $breakdown ??= \App\Support\Billing\InvoiceBreakdown::fromInvoice($invoice);
    $gross = $breakdown->membershipFee;
    $paidAmount = $breakdown->paidAmount;
    $dueAmount = $breakdown->dueAmount;

    $gymDomain = preg_replace('/\s+/', '', strtolower($gymName));
    $gymDomain = preg_replace('/[^a-z0-9]+/', '', (string) $gymDomain);
    @endphp

    <div class="shell">
        <div class="header">
            <table class="header-table">
                <tr>
                    <td class="header-left">
                        <p class="invoice-title">{{ __('app.resources.invoices.singular') }}</p>
                    </td>
                    <td class="header-right">
                        <span class="invoice-meta">#{{ $invoice->number }}</span>
                        <span class="badge {{ $statusBadgeClass }}">{{ $statusLabel }}</span>
                    </td>
                </tr>
            </table>
        </div>

        <div class="accent-line"></div>

        <div class="section">
            <table class="billing-table">
                <tr>
                    <td class="billing-col-left">
                        <p class="label">{{ __('app.invoices.pdf.billed_by') }}</p>
                        @if ($nameType === 'gym_logo' && filled($logo_data_uri))
                            <img src="{{ $logo_data_uri }}" alt="{{ $gymName }}" class="brand-logo">
                        @endif
                        <p class="value-title">{{ $gymName }}</p>
                        <div class="value-line">
                            @if (filled($gymAddress))
                                <div>{{ $gymAddress }}</div>
                            @endif
                            @if (filled($gymRegion))
                                <div>{{ $gymRegion }}</div>
                            @endif
                            @if (filled($gymEmail))
                                <div>{{ $gymEmail }}</div>
                            @endif
                            @if (filled($gymContact))
                                <div>{{ $gymContact }}</div>
                            @endif
                        </div>
                    </td>
                    <td class="billing-col-right">
                        <p class="label">{{ __('app.invoices.pdf.billed_to') }}</p>
                        <p class="value-title">{{ $member?->name ?? '-' }}</p>
                        <div class="value-line">
                            @if (filled($member?->code))
                                <div>{{ __('app.fields.id') }}: {{ $member->code }}</div>
                            @endif
                            @if (filled($member?->email))
                                <div>{{ $member->email }}</div>
                            @endif
                            @if (filled($member?->contact))
                                <div>{{ $member->contact }}</div>
                            @endif
                            @if (filled($member?->address))
                                <div>{{ $member->address }}</div>
                            @endif
                            @if (filled($memberRegion))
                                <div>{{ $memberRegion }}</div>
                            @endif
                        </div>
                    </td>
                </tr>
            </table>

            <table class="details-table">
                <tr>
                    <td class="details-col">
                        <p class="label">{{ __('app.invoices.pdf.invoice_date') }}</p>
                        <p class="meta-value">{{ optional($invoice->date)->translatedFormat('d M Y') ?? __('app.placeholders.na') }}</p>
                    </td>
                    <td class="details-col-center">
                        <p class="label">{{ __('app.fields.due_date') }}</p>
                        <p class="meta-value">{{ optional($invoice->due_date)->translatedFormat('d M Y') ?? __('app.placeholders.na') }}</p>
                    </td>
                    <td class="details-col-right">
                        <p class="label">{{ __('app.invoices.pdf.membership_period') }}</p>
                        <p class="meta-value">
                            @if ($subscription)
                                {{ optional($subscription->start_date)->translatedFormat('d M Y') }} – {{ optional($subscription->end_date)->translatedFormat('d M Y') }}
                            @else
                                {{ __('app.placeholders.na') }}
                            @endif
                        </p>
                    </td>
                </tr>
            </table>

            <table class="items" aria-label="Invoice line items">
                <thead>
                    <tr>
                        <th>{{ __('app.fields.plan') }}</th>
                        <th class="right" style="width: 120pt;">{{ __('app.fields.amount') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>
                            <p class="desc-title">{{ $plan?->name ?? __('app.invoices.pdf.membership') }}</p>
                            @if (filled($plan?->description))
                                <div class="desc-sub">{{ $plan->description }}</div>
                            @elseif ($subscription)
                                <div class="desc-sub">{{ __('app.invoices.pdf.membership_description') }}</div>
                            @endif
                        </td>
                        <td class="right item-amount"><span class="money">{{ $invoice->formatAmount($gross) }}</span></td>
                    </tr>
                    @if ($breakdown->showAdmissionFee())
                        <tr>
                            <td>
                                <p class="desc-title">{{ __('app.fields.admission_fee') }}</p>
                            </td>
                            <td class="right item-amount"><span class="money">{{ $invoice->formatAmount($breakdown->admissionFee) }}</span></td>
                        </tr>
                    @endif
                </tbody>
            </table>

            <table class="totals" aria-label="Invoice totals">
                <tbody>
                    @if ($breakdown->showSubtotal())
                        <tr>
                            <td>{{ __('app.invoices.pdf.subtotal') }}</td>
                            <td class="right strong"><span class="money">{{ $invoice->formatAmount($breakdown->subtotal) }}</span></td>
                        </tr>
                    @endif
                    @if ($breakdown->showDiscount())
                        <tr>
                            <td>{{ $breakdown->discountLabel() }}</td>
                            <td class="right strong">−<span class="money">{{ $invoice->formatAmount($breakdown->discountAmount) }}</span></td>
                        </tr>
                    @endif
                    @if ($breakdown->showTaxableAmount())
                        <tr>
                            <td>{{ __('app.fields.taxable_amount') }}</td>
                            <td class="right strong"><span class="money">{{ $invoice->formatAmount($breakdown->taxableAmount) }}</span></td>
                        </tr>
                    @endif
                    @if ($breakdown->showTax())
                        <tr>
                            <td>{{ $breakdown->taxLabel() }}</td>
                            <td class="right strong"><span class="money">{{ $invoice->formatAmount($breakdown->taxAmount) }}</span></td>
                        </tr>
                    @endif
                    <tr>
                        <td>{{ __('app.fields.total') }}</td>
                        <td class="right strong"><span class="money">{{ $invoice->formatAmount($breakdown->totalAmount) }}</span></td>
                    </tr>
                    @if ($breakdown->showPaidAmount() && $dueAmount > 0)
                        <tr>
                            <td>{{ __('app.invoices.pdf.amount_paid') }}</td>
                            <td class="right strong"><span class="money">{{ $invoice->formatAmount($paidAmount) }}</span></td>
                        </tr>
                    @endif
                    <tr class="spacer-row">
                        <td colspan="2"></td>
                    </tr>
                    <tr class="total-row">
                        <td>
                            @if ($breakdown->isComplimentary())
                                {{ __('app.fields.amount_due') }}
                            @elseif ($dueAmount <= 0)
                                {{ __('app.invoices.pdf.total_paid') }}
                            @else
                                {{ __('app.invoices.pdf.total_due') }}
                            @endif
                        </td>
                        <td class="right amount">
                            <span class="money">{{ $invoice->formatAmount(($dueAmount <= 0 && ! $breakdown->isComplimentary()) ? $paidAmount : $dueAmount) }}</span>
                        </td>
                    </tr>
                    @if ($breakdown->isComplimentary())
                        <tr>
                            <td colspan="2" class="right" style="font-size: 9pt; color: var(--muted); padding-top: 4pt;">
                                {{ __('app.invoices.pdf.no_payment_required') }}
                            </td>
                        </tr>
                    @endif
                </tbody>
            </table>

            @if (filled($invoice->discount_note))
                <div class="notes-section" aria-label="{{ __('app.invoices.pdf.notes') }}" style="margin-top: {{ $notes_margin_top ?? 18 }}pt;">
                    <p class="notes-heading">{{ __('app.invoices.pdf.notes') }}</p>
                    <p class="notes-body">
                        <span class="notes-label">{{ __('app.fields.discount') }}:</span>
                        {{ $invoice->discount_note }}
                    </p>
                </div>
            @endif
        </div>

        <div class="footer">
            {{ __('app.invoices.pdf.footer_tagline', ['domain' => filled($gymDomain) ? $gymDomain : 'gymie']) }}
        </div>
    </div>
</body>

</html>
