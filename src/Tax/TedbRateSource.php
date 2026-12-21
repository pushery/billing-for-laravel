<?php

declare(strict_types=1);

namespace Pushery\Billing\Tax;

use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Asking TEDB what the standard rates are on a given day.
 *
 * ## Why this is its own class
 *
 * Two commands need the same answer for opposite purposes: one compares what we ship against the source,
 * the other proposes a change from it. The envelope, the POST, the row extraction and the `situationOn`
 * reading are identical for both, and identical code written twice is two places one of them can be fixed.
 *
 * The specific way that hurts here is quiet. A parser that drifts does not throw; it returns fewer rows, or
 * the same rows with a field missing, and the caller reports "no change" over a response it failed to read.
 * One reader means the comparing half and the proposing half can never disagree about what the source said.
 *
 * ## No ext-soap
 *
 * TEDB speaks SOAP, but a hand-built envelope over an ordinary HTTP POST is enough and keeps the package
 * free of an extension a consumer would otherwise have to install for a job they may never run.
 *
 * ## Saying which failure
 *
 * A failed ask reports its reason rather than a bare "unreachable". That distinction was paid for once
 * already: three nightly runs reported unreachable while the endpoint answered in 0.2 s from a laptop, and
 * two separate diagnoses of "network problem" were wrong because nothing said otherwise.
 */
final readonly class TedbRateSource
{
    /**
     * The service address and the SOAP action, both as the service's own WSDL names them
     * (`…/tedb/ws/VatRetrievalService.wsdl`).
     *
     * The action is not decoration. Without the header the service answers HTTP 404, which is how the
     * weekly conformity lane reported this source unreachable for five weeks in a row while it was up.
     */
    private const string ENDPOINT = 'https://ec.europa.eu/taxation_customs/tedb/ws/';

    private const string ACTION = 'urn:ec.europa.eu:taxud:tedb:services:v1:VatRetrievalService/RetrieveVatRates';

    /**
     * The member states asked about, in the service's own spelling: `EL` is Greece.
     *
     * Named rather than left empty. The request schema requires at least one code, and an empty list is
     * refused as "The XSD validation failed".
     */
    private const array MEMBER_STATES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES', 'FI', 'FR', 'HR', 'HU',
        'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
    ];

    /**
     * @param  list<array{memberState: string, type: string, rateType: string, value: float, comment: string}>  $rows
     * @param  string  $situationOn  the day the newest situation in the answer began, '' when it said nothing
     * @param  ?string  $failure  why the ask produced nothing, or null when it succeeded
     */
    private function __construct(
        public array $rows,
        public string $situationOn,
        public ?string $failure = null,
    ) {}

    /** Ask the source for the rates in force on one day. */
    public static function on(CarbonImmutable $day): self
    {
        try {
            // No redirect is followed: the rates come from the Commission's service alone, and a 3xx is no success.
            $response = Http::timeout(30)
                ->withoutRedirecting()
                ->withHeaders(['Content-Type' => 'text/xml; charset=utf-8', 'SOAPAction' => '"'.self::ACTION.'"'])
                ->send('POST', self::ENDPOINT, ['body' => self::envelope($day)]);
        } catch (Throwable $e) {
            // A transport failure is not a rate finding. Reported as a failure so whatever the caller
            // returns stays honest about what was actually learned, which is nothing.
            return new self([], '', 'Could not reach the rate source: '.$e->getMessage());
        }

        if (! $response->successful()) {
            return new self([], '', sprintf(
                'The rate source answered HTTP %d%s. First 200 bytes: %s',
                $response->status(),
                // A redirect is not followed, so the failure names where it points: the address of a service
                // that moved for good, or of the page it sends a client to in the meantime.
                $response->redirect() ? ', pointing to '.($response->header('Location') ?: 'no address') : '',
                str_replace(["\n", "\r"], ' ', mb_substr($response->body(), 0, 200)),
            ));
        }

        return new self(self::rowsIn($response->body()), self::situationIn($response->body()));
    }

    /**
     * The SOAP envelope TEDB expects, built by hand so the package needs no ext-soap.
     *
     * The shape follows the service's schema (`VatRetrievalServiceMessage.xsd` and `…Type.xsd`): the
     * request element is `retrieveVatRatesReqMsg`, and its children live in the `:types` namespace. The
     * former `retrieveVatRates` with its children in the message namespace is refused by the schema check.
     */
    private static function envelope(CarbonImmutable $on): string
    {
        $date = $on->toDateString();
        $states = implode('', array_map(static fn (string $code): string => "<t:isoCode>{$code}</t:isoCode>", self::MEMBER_STATES));

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" '
            .'xmlns:m="urn:ec.europa.eu:taxud:tedb:services:v1:IVatRetrievalService" '
            .'xmlns:t="urn:ec.europa.eu:taxud:tedb:services:v1:IVatRetrievalService:types">'
            .'<soap:Body><m:retrieveVatRatesReqMsg>'
            ."<t:memberStates>{$states}</t:memberStates>"
            ."<t:from>{$date}</t:from><t:to>{$date}</t:to>"
            .'</m:retrieveVatRatesReqMsg></soap:Body></soap:Envelope>';
    }

    /**
     * The rate rows in a response.
     *
     * @return list<array{memberState: string, type: string, rateType: string, value: float, comment: string}>
     */
    private static function rowsIn(string $body): array
    {
        $document = new DOMDocument;

        // The answer comes from outside, so libxml reaches no network while it reads it, whatever else it is told.
        if (! @$document->loadXML($body, LIBXML_NONET)) {
            return [];
        }

        $rows = [];

        foreach ($document->getElementsByTagName('vatRateResults') as $node) {
            $rows[] = [
                'memberState' => self::textIn($node, 'memberState'),
                'type' => self::textIn($node, 'type'),
                // Asked directly: `rateTypeIn` already answers '' for a row that carries no rate element,
                // and the reduction drops anything that is not DEFAULT. A pre-check here would only make the
                // fallback below unreachable — a branch that cannot run is a branch nobody can trust.
                'rateType' => self::rateTypeIn($node),
                'value' => (float) self::textIn($node, 'value'),
                // Read so the reduction can recognize a row about a territory outside the VAT area, which
                // the service now reports as an ordinary standard rate with the territory named here.
                'comment' => self::textIn($node, 'comment'),
            ];
        }

        return $rows;
    }

    /**
     * The day the newest rate situation in the response began, or '' when the response names none.
     *
     * The service states `situationOn` on every row now, as the day that row's situation began: one
     * answer for today carries 2026-07-01, 2026-01-01 and 2025-01-01 side by side. Reading the first of
     * them, as this did when the service stated one date for the whole answer, handed the window check an
     * arbitrary row's date. The newest is the one that decides whether the answer can hold for a day: no
     * situation in it may begin after that day. Returned as the date part, since the offset the service
     * appends (`+02:00`) is not part of a calendar date.
     */
    private static function situationIn(string $body): string
    {
        preg_match_all('/<(?:\w+:)?situationOn>(\d{4}-\d{2}-\d{2})/', $body, $matches);

        return $matches[1] === [] ? '' : max($matches[1]);
    }

    private static function rateTypeIn(DOMElement $node): string
    {
        foreach ($node->getElementsByTagName('rate') as $rate) {
            return self::textIn($rate, 'type');
        }

        return '';
    }

    private static function textIn(DOMElement $node, string $tag): string
    {
        foreach ($node->getElementsByTagName($tag) as $child) {
            return trim($child->textContent);
        }

        return '';
    }
}
