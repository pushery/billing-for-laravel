{{--
    The package's own invoice document — the local counterpart to a provider's hosted invoice PDF, for a
    driver that supplies none. Publish it (`php artisan vendor:publish --tag=billing-views`) to
    override the layout. All amounts are pre-formatted by the renderer; this template is presentation only.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('billing::invoice.title', ['number' => $number]) }}</title>
    <style>
        body { font-family: DejaVu Sans, Arial, sans-serif; color: #1a1a1a; font-size: 12px; line-height: 1.5; margin: 40px; }
        h1 { font-size: 20px; margin: 0 0 4px; }
        .parties { width: 100%; margin: 24px 0; }
        .parties td { vertical-align: top; width: 50%; }
        .muted { color: #666; }
        table.lines { width: 100%; border-collapse: collapse; margin-top: 16px; }
        table.lines th, table.lines td { text-align: left; padding: 6px 8px; border-bottom: 1px solid #ddd; }
        table.lines td.num, table.lines th.num { text-align: right; }
        table.totals { width: 40%; margin-left: auto; margin-top: 16px; border-collapse: collapse; }
        table.totals td { padding: 4px 8px; }
        table.totals td.num { text-align: right; }
        table.totals tr.total td { border-top: 2px solid #1a1a1a; font-weight: bold; }
        .note { margin-top: 24px; }
{{-- The rule and the paragraph of the application's note start at the margin, so a document without one renders
     without any trace of them. --}}@if (($note ?? '') !== '')
        p.application { white-space: pre-line; }
@endif
    </style>
</head>
<body>
    <h1>{{ $isCorrection ? __('billing::invoice.correction') : __('billing::invoice.invoice') }}</h1>
    <p class="muted">
        {{ __('billing::invoice.number', ['number' => $number]) }}
        @if ($issuedAt)
            &middot; {{ __('billing::invoice.issued', ['date' => \Pushery\Billing\Support\LocalizedDate::long($issuedAt)]) }}
        @endif
        @if ($correctsNumber)
            {{-- A correction that does not name what it corrects is one nobody can act on. The XML has
                 carried this as BT-25 all along; the half a person opens said nothing. --}}
            <br>{{ __('billing::invoice.corrects', ['number' => $correctsNumber]) }}
        @endif
        @if ($reinstatesNumber)
            {{-- An invoice that charges a credited amount again names the invoice it charges again, as the XML does in
                 BT-25, so it does not read as a second charge for the same sale. --}}
            <br>{{ __('billing::invoice.reinstates', ['number' => $reinstatesNumber]) }}
        @endif
{{-- When the supply took place, as the XML states it in BT-72 to BT-74. These directives start at the margin, so a
     document that states neither a period nor a day renders without any trace of them. --}}@if ($servicePeriod)
            <br>{{ __('billing::invoice.service_period', $servicePeriod) }}
@endif
@foreach ($supplyDays as $supplyDay)
            <br>{{ __('billing::invoice.supplied_on', ['date' => $supplyDay]) }}
@endforeach
    </p>

    @if ($selfBilled)
        {{-- Who wrote the document, stated where the recipient will see it. A settlement note the platform
             wrote on the supplier's behalf is a different thing from an invoice the supplier issued, and
             the difference decides who owes the tax. --}}
        <p class="note">{{ __('billing::invoice.self_billed_note') }}</p>
    @endif

    <table class="parties">
        <tr>
            <td>
                <strong>{{ __('billing::invoice.from') }}</strong><br>
                {{ $seller['name'] ?? '' }}<br>
                {{ $seller['address'] ?? '' }}<br>
                {{ trim(($seller['postcode'] ?? '').' '.($seller['city'] ?? '')) }}<br>
                {{ $seller['country'] ?? '' }}
                @if (! empty($seller['vat_id']))
                    <br>{{ __('billing::invoice.vat_id', ['id' => $seller['vat_id']]) }}
                @endif
{{-- Only a seller has one. At the margin, so a seller without it renders without any trace of these lines. --}}@if (! empty($seller['tax_number']))
                    <br>{{ __('billing::invoice.tax_number', ['id' => $seller['tax_number']]) }}
@endif
            </td>
            <td>
                @if ($itemisesTax)
                <strong>{{ __('billing::invoice.to') }}</strong><br>
                {{ $buyer['name'] ?? '' }}<br>
                {{ $buyer['address'] ?? '' }}<br>
                {{ trim(($buyer['postcode'] ?? '').' '.($buyer['city'] ?? '')) }}<br>
                {{ $buyer['country'] ?? '' }}
                @if (! empty($buyer['vat_id']))
                    <br>{{ __('billing::invoice.vat_id', ['id' => $buyer['vat_id']]) }}
                @endif
                @endif
            </td>
        </tr>
    </table>

    @if (! empty($lines))
        <table class="lines">
            <thead>
                <tr>
                    <th>{{ __('billing::invoice.description') }}</th>
                    <th class="num">{{ __('billing::invoice.quantity') }}</th>
                    <th class="num">{{ __('billing::invoice.unit_price') }}</th>
                    <th class="num">{{ __('billing::invoice.vat_rate') }}</th>
                    <th class="num">{{ __('billing::invoice.net') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($lines as $line)
                    <tr>
                        <td>{{ $line['description'] }}@if ($line['period'])<br><span class="muted">{{ __('billing::invoice.service_period', $line['period']) }}</span>@elseif ($line['day'])<br><span class="muted">{{ __('billing::invoice.supplied_on', ['date' => $line['day']]) }}</span>@endif</td>
                        <td class="num">{{ $line['quantity'] }}</td>
                        <td class="num">{{ $line['unitPrice'] }}</td>
                        <td class="num">{{ $line['rate'] }}</td>
                        <td class="num">{{ $line['net'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <table class="totals">
        @if ($itemisesTax)
        <tr>
            <td>{{ __('billing::invoice.subtotal') }}</td>
            <td class="num">{{ $subtotal }}</td>
        </tr>
        <tr>
            <td>{{ $reverseCharge ? __('billing::invoice.vat_reverse_charge') : __('billing::invoice.vat') }}</td>
            <td class="num">{{ $tax }}</td>
        </tr>
        @elseif ($collected !== null)
        {{-- The rate stated over the amount that carries it. An amount collected on behalf of the seller carries
             none, and a total stated as including the rate would claim the tax on that amount as well. --}}
        <tr>
            <td>{{ __('billing::invoice.total_including_vat', ['rate' => $taxRate]) }}</td>
            <td class="num">{{ $supplyTotal }}</td>
        </tr>
        @endif
        @if ($collected !== null)
        <tr>
            <td>{{ __('billing::invoice.collected_on_behalf') }}</td>
            <td class="num">{{ $collected }}</td>
        </tr>
        @endif
        <tr class="total">
            <td>{{ $itemisesTax || $collected !== null || $marginScheme ? __('billing::invoice.total') : __('billing::invoice.total_including_vat', ['rate' => $taxRate]) }}</td>
            <td class="num">{{ $total }}</td>
        </tr>
    </table>

    @if ($marginScheme && $marginNote)
        <p class="note">{{ $marginNote }}</p>
    @endif

    @if ($reverseCharge || $vatNote)
        <p class="note muted">{{ $vatNote ?? __('billing::invoice.reverse_charge_note') }}</p>
    @endif
{{-- What the application says on this document, as it was worded when the document was issued. --}}@if (($note ?? '') !== '')
    <p class="note application">{{ $note }}</p>
@endif
</body>
</html>
