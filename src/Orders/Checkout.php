<?php

declare(strict_types=1);

namespace SmoothEntree\Orders;

use SmoothEntree\Events\EventTable;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;
use SmoothEntree\Support\Settings;
use SmoothEntree\Support\Uuid;
use SmoothEntree\Tax\VatCalculator;
use SmoothEntree\Tickets\Codes;
use SmoothEntree\Tickets\Inventory;
use SmoothEntree\Tickets\SeatPlan;
use SmoothEntree\Tickets\Seats;
use SmoothEntree\Tickets\SeatUnavailable;
use SmoothEntree\Tickets\TicketTypeRepository;
use SmoothEntree\Payments\PlatformFee;

/**
 * Van een winkelwagentje naar een order met gereserveerde voorraad.
 *
 * De hele functie draait in een transactie. Of alles lukt (voorraad, order,
 * regels, kaartjes) of er verandert niets. Half gereserveerde voorraad zonder
 * order is precies het soort spook dat pas op een drukke zondag opvalt.
 */
final class Checkout
{
    public function __construct(
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly TicketRepository $tickets = new TicketRepository(),
        private readonly TicketTypeRepository $ticketTypes = new TicketTypeRepository(),
    ) {
    }

    /**
     * @param array{
     *   event_id:int,
     *   items: array<int, array{ticket_type_id:int, qty:int, attendees?:array<int, array<string,mixed>>}>,
     *   buyer: array{name:string, email:string, phone?:string, marketing_optin?:bool},
     *   locale?:string, source?:string, seats?:array<int, string>
     * } $input
     */
    public function create(array $input): CheckoutResult
    {
        $eventId = (int) ($input['event_id'] ?? 0);
        $event = EventTable::find($eventId);

        if (null === $event) {
            return CheckoutResult::failure('unknown_event', __('This event does not exist.', 'smooth-entree'));
        }

        if ('cancelled' === $event['status']) {
            return CheckoutResult::failure(
                'event_cancelled',
                __('This event has been cancelled.', 'smooth-entree')
            );
        }

        // Aan de deur staat de gast voor je neus. Een adres verzinnen om het
        // formulier tevreden te stellen is erger dan geen adres: dan gaat er
        // post naar iemand die niet bestaat, en staat die bestelling voorgoed
        // in het lijstje "kaartjes niet ontvangen".
        $atDoor = 'admin' === ($input['source'] ?? '');

        $buyer = $this->sanitizeBuyer($input['buyer'] ?? [], $atDoor);
        if (null === $buyer) {
            return CheckoutResult::failure(
                'invalid_buyer',
                __('Enter a name and a valid email address.', 'smooth-entree')
            );
        }

        $items = $this->sanitizeItems($input['items'] ?? []);
        if (! $items) {
            return CheckoutResult::failure('empty_cart', __('Choose a ticket first.', 'smooth-entree'));
        }

        $types = $this->ticketTypes->findMany(array_column($items, 'ticket_type_id'));
        $validation = $this->validateItems($items, $types, $eventId, $event, $atDoor);
        if ($validation instanceof CheckoutResult) {
            return $validation;
        }

        $chosenSeats = $this->sanitizeSeats($input['seats'] ?? []);
        $validation = $this->validateSeats($chosenSeats, $items, $eventId);
        if ($validation instanceof CheckoutResult) {
            return $validation;
        }

        $lines = $this->applyLineFilter($this->buildLines($items, $types, $atDoor), $eventId, $items, $input);
        $totals = VatCalculator::calculate($lines);

        if ($totals['total_cents'] < 0) {
            // Een korting die groter is dan de bestelling levert geen order met
            // een negatief bedrag op: dat is niets om af te rekenen en niets om
            // terug te betalen. De kortingsregels vervallen dan gewoon.
            $lines = array_values(
                array_filter($lines, static fn (array $line): bool => 'discount' !== $line['type'])
            );
            $totals = VatCalculator::calculate($lines);
        }

        $locale = $this->resolveLocale($input['locale'] ?? null);
        $quantities = [];
        foreach ($items as $item) {
            $quantities[$item['ticket_type_id']] = ($quantities[$item['ticket_type_id']] ?? 0) + $item['qty'];
        }

        /*
         * Bij genummerde plaatsen kan een automatisch gekozen stoel net door
         * een ander zijn vastgezet tussen kijken en vastzetten. Dan draait de
         * hele bestelling terug en zoeken we opnieuw; de tweede keer ziet de
         * zoektocht die stoel wel als bezet.
         */
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->placeOrder($event, $eventId, $items, $types, $lines, $totals, $buyer, $locale, $quantities, $input, $chosenSeats);
            } catch (SeatUnavailable $e) {
                if (SeatUnavailable::RACE === $e->reason && $attempt < 3) {
                    continue;
                }

                return $this->seatFailure($e, $types);
            }
        }
    }

    /**
     * De bestelling zelf, in een transactie: voorraad, order, regels, kaartjes
     * en stoelen lukken samen of niet.
     *
     * @param array<string, mixed> $event
     * @param array<int, array{ticket_type_id:int, qty:int, attendees:array<int, array<string,mixed>>}> $items
     * @param array<int, array<string, mixed>> $types
     * @param array<int, array<string, mixed>> $lines
     * @param array<string, mixed> $totals
     * @param array<string, mixed> $buyer
     * @param array<int, int> $quantities
     * @param array<string, mixed> $input
     * @param array<int, string> $chosenSeats
     */
    private function placeOrder(
        array $event,
        int $eventId,
        array $items,
        array $types,
        array $lines,
        array $totals,
        array $buyer,
        string $locale,
        array $quantities,
        array $input,
        array $chosenSeats
    ): CheckoutResult {
        try {
            return Db::transaction(
                function () use ($event, $eventId, $items, $types, $lines, $totals, $buyer, $locale, $quantities, $input, $chosenSeats): CheckoutResult {
                    $reserved = Inventory::reserve($eventId, $quantities);

                    if (true !== $reserved) {
                        // De transactie terugdraaien gebeurt door de exception
                        // in Db::transaction; hier alleen het nette antwoord.
                        throw new SoldOutException(
                            (int) $reserved['ticket_type_id'],
                            (int) $reserved['available']
                        );
                    }

                    $orderId = $this->orders->insert(
                        [
                            'uuid' => Uuid::v4(),
                            'number' => OrderNumber::nextAvailable(),
                            'event_id' => $eventId,
                            'status' => OrderStatus::PENDING,
                            'locale' => $locale,
                            'currency' => (string) Settings::get('currency', 'EUR'),
                            'subtotal_cents' => $this->sumByType($lines, 'ticket'),
                            'fee_cents' => $this->sumByType($lines, 'fee'),
                            'discount_cents' => abs($this->sumByType($lines, 'discount')),
                            'total_cents' => $totals['total_cents'],
                            'vat_cents' => $totals['vat_cents'],
                            'buyer_name' => $buyer['name'],
                            'buyer_email' => $buyer['email'],
                            'buyer_phone' => $buyer['phone'],
                            'buyer_country' => $buyer['country'],
                            'marketing_optin' => $buyer['marketing_optin'] ? 1 : 0,
                            'access_token' => Uuid::token(16),
                            'reserved_until' => Clock::sqlPlusMinutes(
                                max(5, Settings::int('reservation_minutes'))
                            ),
                            'source' => in_array($input['source'] ?? '', ['admin', 'import'], true)
                                ? (string) $input['source']
                                : 'web',
                        ]
                    );

                    $created = $this->persistLinesAndTickets($orderId, $eventId, $items, $types, $lines, $totals);

                    // Stoelen in dezelfde transactie: lukt er een niet, dan
                    // draait ook de voorraad hierboven terug.
                    Seats::assignNew($eventId, $orderId, $created, $chosenSeats);

                    return CheckoutResult::success(
                        $orderId,
                        (string) $this->orders->find($orderId)['uuid'],
                        ['total_cents' => $totals['total_cents']]
                    );
                }
            );
        } catch (SoldOutException $e) {
            return CheckoutResult::failure(
                $e->available > 0 ? 'not_enough_left' : 'sold_out',
                $this->shortageMessage($e, $types),
                ['ticket_type_id' => $e->ticketTypeId, 'available' => $e->available]
            );
        }
    }

    /**
     * Wat de gast hoort als een stoel niet lukt.
     *
     * @param array<int, array<string, mixed>> $types
     */
    private function seatFailure(SeatUnavailable $e, array $types): CheckoutResult
    {
        if (SeatUnavailable::NO_SEATS === $e->reason) {
            $name = (string) ($types[$e->ticketTypeId]['name'] ?? '');

            return CheckoutResult::failure(
                'no_seats',
                sprintf(
                    /* translators: %s: ticket type name */
                    __('There are not enough seats left for "%s" that can be assigned automatically. Choose your seats on the seating plan.', 'smooth-entree'),
                    $name
                ),
                ['ticket_type_id' => $e->ticketTypeId, 'seats' => []]
            );
        }

        return CheckoutResult::failure(
            'seat_taken',
            __('Someone else has just taken one of your seats. Choose another seat.', 'smooth-entree'),
            ['ticket_type_id' => $e->ticketTypeId, 'seats' => $e->seats]
        );
    }

    /**
     * Gekozen stoelen uit de invoer: een lijst sleutels, elk maar een keer.
     *
     * @param mixed $raw
     * @return array<int, string>
     */
    private function sanitizeSeats($raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $seat) {
            if (! is_scalar($seat)) {
                continue;
            }

            $seat = mb_substr(sanitize_text_field((string) $seat), 0, 60);
            if ('' !== $seat) {
                $out[$seat] = $seat;
            }
        }

        return array_slice(array_values($out), 0, 200);
    }

    /**
     * Klopt wat de gast op de plattegrond koos? Elke stoel bestaat, is te
     * koop, hoort bij een kaartsoort uit het mandje, en per kaartsoort zijn er
     * niet meer stoelen gekozen dan kaartjes. Minder mag: de rest wijzen we
     * dan zelf toe.
     *
     * Of de stoel nog vrij is, zegt pas de database bij het vastzetten.
     *
     * @param array<int, string> $chosen
     * @param array<int, array{ticket_type_id:int, qty:int}> $items
     */
    private function validateSeats(array $chosen, array $items, int $eventId): ?CheckoutResult
    {
        if (! $chosen) {
            return null;
        }

        $plan = SeatPlan::forEvent($eventId);
        $seats = null !== $plan ? SeatPlan::seats($plan) : [];

        $qty = [];
        foreach ($items as $item) {
            $qty[$item['ticket_type_id']] = ($qty[$item['ticket_type_id']] ?? 0) + $item['qty'];
        }

        $perType = [];
        foreach ($chosen as $key) {
            $seat = $seats[$key] ?? null;

            if (null === $seat || $seat['blocked'] || ! isset($qty[$seat['type']])) {
                return CheckoutResult::failure(
                    'unknown_seat',
                    __('One of the chosen seats is not available. Choose your seats again.', 'smooth-entree'),
                    ['seats' => [$key]]
                );
            }

            $perType[$seat['type']] = ($perType[$seat['type']] ?? 0) + 1;

            if ($perType[$seat['type']] > $qty[$seat['type']]) {
                return CheckoutResult::failure(
                    'too_many_seats',
                    __('You chose more seats than tickets.', 'smooth-entree')
                );
            }
        }

        return null;
    }

    /**
     * Wat de gast te zien krijgt als het net niet meer past.
     *
     * Er zijn twee soorten "vol". De kaartsoort kan op zijn, en dan wil je de
     * naam noemen: dan snapt de gast dat de late kaartjes er nog wel zijn. Of
     * de zaal is vol, over alle soorten heen, en dan is er geen naam om te
     * noemen. Dat laatste geval leverde letterlijk 'Er zijn nog maar 1
     * kaartjes van "".' op, precies op het moment dat iemand zijn geld wil
     * geven.
     *
     * @param array<int, array<string, mixed>> $types
     */
    private function shortageMessage(SoldOutException $e, array $types): string
    {
        if ($e->available <= 0) {
            return __('These tickets have just sold out.', 'smooth-entree');
        }

        $naam = (string) ($types[$e->ticketTypeId]['name'] ?? '');

        if ('' === $naam) {
            return sprintf(
                /* translators: %d: number of places still available */
                _n(
                    'Only %d place left for this event.',
                    'Only %d places left for this event.',
                    $e->available,
                    'smooth-entree'
                ),
                $e->available
            );
        }

        return sprintf(
            /* translators: 1: quantity, 2: ticket type name */
            _n(
                'Only %1$d ticket of "%2$s" left.',
                'Only %1$d tickets of "%2$s" left.',
                $e->available,
                'smooth-entree'
            ),
            $e->available,
            $naam
        );
    }

    /**
     * @param array<int, array{ticket_type_id:int, qty:int, attendees:array<int, array<string,mixed>>}> $items
     * @param array<int, array<string, mixed>> $types
     * @param array<int, array{qty:int, unit_price_cents:int, vat_rate:float, type:string, description:string, ticket_type_id:int|null}> $lines
     * @param array{lines: array<int, array{total_cents:int, vat_cents:int}>} $totals
     * @return array<int, array{id:int, ticket_type_id:int}> de kaartjes die erbij kwamen
     */
    private function persistLinesAndTickets(
        int $orderId,
        int $eventId,
        array $items,
        array $types,
        array $lines,
        array $totals
    ): array {
        $created = [];

        foreach ($lines as $index => $line) {
            $lineId = $this->orders->insertLine(
                [
                    'order_id' => $orderId,
                    'type' => $line['type'],
                    'ticket_type_id' => $line['ticket_type_id'],
                    'description' => $line['description'],
                    'qty' => $line['qty'],
                    'unit_price_cents' => $line['unit_price_cents'],
                    'vat_rate' => $line['vat_rate'],
                    'vat_cents' => $totals['lines'][$index]['vat_cents'],
                    'total_cents' => $totals['lines'][$index]['total_cents'],
                ]
            );

            if ('ticket' !== $line['type'] || null === $line['ticket_type_id']) {
                continue;
            }

            // Een rij per kaartje, ook bij qty 3. Alleen dan heeft elk kaartje
            // een eigen code, een eigen bezoeker en een eigen scanstatus.
            $item = $items[$index] ?? null;
            for ($n = 0; $n < $line['qty']; $n++) {
                $answers = $item['attendees'][$n] ?? [];
                $attendeeName = isset($answers['name']) ? (string) $answers['name'] : null;
                unset($answers['name']);

                $ticketId = $this->tickets->insert(
                    [
                        'order_id' => $orderId,
                        'order_line_id' => $lineId,
                        'event_id' => $eventId,
                        'ticket_type_id' => $line['ticket_type_id'],
                        'code' => Codes::generateUnique(),
                        'status' => TicketStatus::PENDING,
                        'attendee_name' => $attendeeName,
                        'answers_json' => $answers ? (string) wp_json_encode($answers) : null,
                    ]
                );

                $created[] = ['id' => $ticketId, 'ticket_type_id' => (int) $line['ticket_type_id']];
            }
        }

        return $created;
    }

    /**
     * @param array<int, mixed> $raw
     * @return array<int, array{ticket_type_id:int, qty:int, attendees:array<int, array<string,mixed>>}>
     */
    private function sanitizeItems(array $raw): array
    {
        $items = [];

        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $id = (int) ($entry['ticket_type_id'] ?? 0);
            $qty = (int) ($entry['qty'] ?? 0);

            if ($id <= 0 || $qty <= 0) {
                continue;
            }

            $attendees = [];
            foreach ((array) ($entry['attendees'] ?? []) as $attendee) {
                if (! is_array($attendee)) {
                    continue;
                }
                $clean = [];
                foreach ($attendee as $key => $value) {
                    $clean[sanitize_key((string) $key)] = sanitize_text_field((string) $value);
                }
                $attendees[] = $clean;
            }

            $items[] = ['ticket_type_id' => $id, 'qty' => $qty, 'attendees' => $attendees];
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array{name:string, email:string, phone:?string, country:?string, marketing_optin:bool}|null
     */
    private function sanitizeBuyer(array $raw, bool $emailOptional = false): ?array
    {
        $name = trim(sanitize_text_field((string) ($raw['name'] ?? '')));
        $email = sanitize_email((string) ($raw['email'] ?? ''));

        if ('' === $name) {
            return null;
        }

        if ('' === $email && $emailOptional) {
            $email = '';
        } elseif (! is_email($email)) {
            return null;
        }

        $country = strtoupper(substr(sanitize_text_field((string) ($raw['country'] ?? '')), 0, 2));

        return [
            'name' => $name,
            'email' => $email,
            'phone' => '' !== ($raw['phone'] ?? '') ? sanitize_text_field((string) $raw['phone']) : null,
            'country' => 2 === strlen($country) ? $country : null,
            'marketing_optin' => (bool) ($raw['marketing_optin'] ?? false),
        ];
    }

    /**
     * @param array<int, array{ticket_type_id:int, qty:int}> $items
     * @param array<int, array<string, mixed>> $types
     * @param array<string, mixed> $event
     */
    private function validateItems(array $items, array $types, int $eventId, array $event, bool $atDoor = false): ?CheckoutResult
    {
        foreach ($items as $item) {
            $type = $types[$item['ticket_type_id']] ?? null;

            if (null === $type || (int) $type['event_id'] !== $eventId) {
                return CheckoutResult::failure(
                    'unknown_ticket_type',
                    __('One of the chosen tickets no longer exists.', 'smooth-entree')
                );
            }

            // Aan de deur gelden de uren van de deur, niet die van de site:
            // na de aanvang lopen juist de mensen zonder kaartje binnen.
            $onSale = $atDoor
                ? TicketTypeRepository::isOnSaleAtDoor($type, $event)
                : TicketTypeRepository::isOnSale($type, $event);

            if (! $onSale) {
                return CheckoutResult::failure(
                    'sales_closed',
                    sprintf(
                        /* translators: %s: ticket type name */
                        __('Sales for "%s" are closed.', 'smooth-entree'),
                        (string) $type['name']
                    )
                );
            }

            $min = (int) $type['min_per_order'];
            $max = (int) $type['max_per_order'];

            if ($item['qty'] < $min || ($max > 0 && $item['qty'] > $max)) {
                return CheckoutResult::failure(
                    'quantity_out_of_range',
                    sprintf(
                        /* translators: 1: minimum, 2: maximum, 3: ticket type name */
                        __('For "%3$s" you can order at least %1$d and at most %2$d tickets.', 'smooth-entree'),
                        $min,
                        $max,
                        (string) $type['name']
                    )
                );
            }
        }

        return null;
    }

    /**
     * @param array<int, array{ticket_type_id:int, qty:int}> $items
     * @param array<int, array<string, mixed>> $types
     * @return array<int, array{qty:int, unit_price_cents:int, vat_rate:float, type:string, description:string, ticket_type_id:int|null}>
     */
    private function buildLines(array $items, array $types, bool $atDoor = false): array
    {
        $lines = [];

        foreach ($items as $item) {
            $type = $types[$item['ticket_type_id']];

            // Prijs, omschrijving en btw-tarief worden hier vastgelegd. Wijzigt
            // de kroeg morgen de prijs, dan blijft deze order kloppen.
            $lines[] = [
                'type' => 'ticket',
                'ticket_type_id' => (int) $type['id'],
                'description' => (string) $type['name'],
                'qty' => $item['qty'],
                'unit_price_cents' => (int) $type['price_cents'],
                'vat_rate' => (float) $type['vat_rate'],
            ];
        }

        $feeCents = Settings::int('service_fee_cents');
        $ticketCount = array_sum(array_column($items, 'qty'));

        if ($feeCents > 0 && $ticketCount > 0) {
            // Servicekosten volgen het tarief van het kaartje: het is een
            // bijkomende dienst bij de toegang, geen losse prestatie.
            $firstRate = (float) $types[$items[0]['ticket_type_id']]['vat_rate'];

            $lines[] = [
                'type' => 'fee',
                'ticket_type_id' => null,
                'description' => Settings::serviceFeeLabel(),
                'qty' => $ticketCount,
                'unit_price_cents' => $feeCents,
                'vat_rate' => $firstRate,
            ];
        }

        // De servicekosten van Smooth Entree: alleen als de site aan Mollie
        // gekoppeld is (anders is er geen application fee mogelijk) en alleen
        // over betaalde kaartjes. Een eigen regel op de bon, zodat de gast
        // ziet wat het kaartje kost en wat het platform kost.
        //
        // Het btw-tarief is dat van een eigen verkoop van Smooth Entree aan de
        // gast (21%). Dat is het voorstel dat bij de boekhouder ligt; valt dat
        // anders uit, dan is dit de enige regel die verandert.
        // En alleen als de provider die de betaling gaat doen de fee kan
        // afsplitsen; anders betaalt de gast iets wat nergens heen gaat.
        //
        // Welke provider dat wordt vragen we op dezelfde manier als bij het
        // betalen zelf, en het bedrag vragen we aan die provider. Stond hier
        // eerst vast Mollie, dan bleef de regel weg op een site die alleen
        // Stripe heeft, en liep Smooth Entree haar vergoeding mis.
        // En alleen als de zaak hem doorberekent. Staat dat vinkje uit, dan
        // komt er geen regel op de bon en betaalt de zaak de vergoeding zelf:
        // ze wordt nog steeds bij de betaling afgesplitst, alleen niet meer
        // boven op de kaartprijs. Zie PaymentSync::platformFeeFor().
        //
        // Het bedrag hangt af van de kaartprijs (10 cent onder de 20 euro,
        // 25 cent vanaf 20 euro), dus per bedrag een regel: wie een kaartje
        // van 15 en een van 25 euro koopt, ziet 1 x 0,10 en 1 x 0,25.
        //
        // Niet aan de deur: contant of met de pin van de zaak valt er niets
        // af te splitsen, en dan zou de gast een vergoeding betalen die
        // nergens heen gaat.
        $gateway = PlatformFee::gateway();
        $perFee = [];

        // Is het tarief ouder dan een dag, dan eerst ophalen: een wijziging
        // in het beheer van smoothentree.com geldt dan al voor deze bestelling,
        // ook als de planner van WordPress hier dagen niet gedraaid heeft.
        // Ook als de zaak de vergoeding draagt, want PaymentSync rekent die bij
        // het betalen uit hetzelfde tarief. Alleen bij betaalde kaartjes online.
        $paid = array_filter($items, static fn (array $item): bool => (int) $types[$item['ticket_type_id']]['price_cents'] > 0);

        if (! $atDoor && $paid) {
            PlatformFee::refreshIfOld($gateway);
        }

        foreach ($atDoor ? [] : $items as $item) {
            $fee = PlatformFee::forGuest((int) $types[$item['ticket_type_id']]['price_cents'], $gateway);

            if ($fee > 0) {
                $perFee[$fee] = ($perFee[$fee] ?? 0) + $item['qty'];
            }
        }

        ksort($perFee);

        foreach ($perFee as $fee => $qty) {
            $lines[] = [
                'type' => 'platform_fee',
                'ticket_type_id' => null,
                'description' => __('Smooth Entree service fee', 'smooth-entree'),
                'qty' => $qty,
                'unit_price_cents' => $fee,
                'vat_rate' => 21.0,
            ];
        }

        return $lines;
    }

    /**
     * De laatste kans om er regels bij te zetten voordat de btw berekend wordt.
     *
     * Hier haakt straks een kortingscode aan: een regel met type 'discount',
     * een negatieve unit_price_cents en het btw-tarief van het kaartje waar de
     * korting op slaat. Servicekosten kunnen op dezelfde manier weg of erbij.
     *
     * Kaartregels komen niet uit de filter terug maar blijven zoals ze waren.
     * Die bepalen wat er gereserveerd wordt en welke kaartjes er ontstaan, dus
     * daar hoort een add-on niet tussen te kunnen komen. Hetzelfde geldt voor
     * de servicekosten van Smooth Entree: die staan buiten het bereik van een
     * add-on, anders zou een plugin van derden ze stilletjes kunnen weghalen.
     * Alles wat wel terugkomt gaat door dezelfde controle als invoer van
     * buiten, want een fout in een add-on mag geen scheve order opleveren.
     *
     * @param array<int, array<string, mixed>> $lines
     * @param array<int, array{ticket_type_id:int, qty:int}> $items
     * @param array<string, mixed> $input de ruwe invoer, ongefilterd
     * @return array<int, array<string, mixed>>
     */
    private function applyLineFilter(array $lines, int $eventId, array $items, array $input): array
    {
        $filtered = apply_filters('smoothentree_order_lines', $lines, $eventId, $items, $input);

        if (! is_array($filtered) || $filtered === $lines) {
            return $lines;
        }

        $extra = [];

        foreach ($filtered as $line) {
            if (! is_array($line) || ! in_array($line['type'] ?? '', ['fee', 'discount'], true)) {
                continue;
            }

            // qty is SMALLINT UNSIGNED; een aantal daarbuiten is een fout in de
            // add-on en geen reden om de hele bestelling te laten mislukken.
            $qty = (int) ($line['qty'] ?? 0);

            if ($qty < 1 || $qty > 65535) {
                continue;
            }

            $extra[] = [
                'type' => (string) $line['type'],
                'ticket_type_id' => isset($line['ticket_type_id']) ? (int) $line['ticket_type_id'] : null,
                'description' => mb_substr(sanitize_text_field((string) ($line['description'] ?? '')), 0, 190),
                'qty' => $qty,
                'unit_price_cents' => (int) ($line['unit_price_cents'] ?? 0),
                'vat_rate' => (float) ($line['vat_rate'] ?? 0),
            ];
        }

        return array_merge(
            array_values(array_filter($lines, static fn (array $line): bool => 'ticket' === $line['type'])),
            $extra,
            array_values(array_filter($lines, static fn (array $line): bool => 'platform_fee' === $line['type']))
        );
    }

    /** @param array<int, array{type:string, qty:int, unit_price_cents:int}> $lines */
    private function sumByType(array $lines, string $type): int
    {
        $sum = 0;
        foreach ($lines as $line) {
            if ($line['type'] === $type) {
                $sum += $line['qty'] * $line['unit_price_cents'];
            }
        }

        return $sum;
    }

    private function resolveLocale(?string $requested): string
    {
        $available = array_merge(['nl_NL'], get_available_languages());

        if (null !== $requested && in_array($requested, $available, true)) {
            return $requested;
        }

        return determine_locale();
    }
}
