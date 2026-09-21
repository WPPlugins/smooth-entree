<?php

declare(strict_types=1);

namespace SmoothEntree\Support;

use RuntimeException;
use Throwable;

/**
 * Alles wat met transacties, rijvergrendeling en deadlocks te maken heeft.
 *
 * De hele voorraadlogica leunt hierop: twee gasten die tegelijk de laatste
 * kaart kopen worden niet in PHP uit elkaar gehouden maar door InnoDB, en dat
 * werkt alleen als de transactiegrenzen op een plek staan.
 */
final class Db
{
    private const DEADLOCK = 1213;
    private const LOCK_TIMEOUT = 1205;

    /** Prefix van de plugintabellen op deze site (multisite-proof). */
    public static function prefix(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'smoothentree_';
    }

    public static function table(string $name): string
    {
        return self::prefix() . $name;
    }

    /**
     * Voert $work uit binnen een transactie. Bij een deadlock (twee checkouts
     * die elkaars rijen in andere volgorde raken) wordt het opnieuw geprobeerd;
     * dat is normaal gedrag van InnoDB en geen fout.
     *
     * @template T
     * @param callable():T $work
     * @return T
     */
    public static function transaction(callable $work, int $attempts = 3)
    {
        global $wpdb;

        $lastError = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $wpdb->query('START TRANSACTION');

            try {
                $result = $work();
                $wpdb->query('COMMIT');

                return $result;
            } catch (Throwable $e) {
                $wpdb->query('ROLLBACK');

                if (self::isRetryable($e) && $attempt < $attempts) {
                    $lastError = $e;
                    // Korte, oplopende pauze zodat de winnaar kan afronden.
                    usleep(random_int(20, 120) * 1000 * $attempt);
                    continue;
                }

                throw $e;
            }
        }

        // De oorspronkelijke fout zegt meer dan een samenvatting ervan.
        if ($lastError instanceof Throwable) {
            throw $lastError;
        }

        throw new RuntimeException('Transaction failed after several attempts');
    }

    /**
     * Vergrendelt een orderrij tot het einde van de transactie. Elke
     * statusovergang loopt hierlangs, zodat een webhook en de bedankt-pagina
     * die tegelijk binnenkomen elkaar niet in de wielen rijden.
     *
     * @return array<string, mixed>|null
     */
    public static function lockOrder(int $orderId): ?array
    {
        global $wpdb;

        if (! self::inTransaction()) {
            throw new RuntimeException('lockOrder() must be called inside Db::transaction()');
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE id = %d FOR UPDATE',
                self::table('orders'),
                $orderId
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /** Of we binnen een eigen transactie zitten. */
    public static function inTransaction(): bool
    {
        global $wpdb;

        $value = $wpdb->get_var('SELECT @@in_transaction');

        if (null !== $value) {
            return (bool) (int) $value;
        }

        // MySQL kent @@in_transaction niet; MariaDB wel. Terugvallen op de
        // aanname dat de aanroeper het goed doet is hier veiliger dan hard
        // falen, want dit is alleen een vangnet voor programmeerfouten.
        return true;
    }

    private static function isRetryable(Throwable $e): bool
    {
        global $wpdb;

        $code = $e->getCode();
        if (self::DEADLOCK === $code || self::LOCK_TIMEOUT === $code) {
            return true;
        }

        $error = (string) ($wpdb->last_error ?? '');

        return str_contains($error, 'Deadlock found')
            || str_contains($error, 'Lock wait timeout exceeded');
    }

    /**
     * Draait een UPDATE en geeft terug hoeveel rijen echt gewijzigd zijn.
     * Voor voorwaardelijke voorraad-UPDATEs is 0 het antwoord "uitverkocht",
     * en dat is een geldig antwoord, geen fout.
     */
    public static function updateRows(string $sql): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- de aanroeper geeft een string die al door $wpdb->prepare() is gegaan.
        $result = $wpdb->query($sql);

        if (false === $result) {
            throw new RuntimeException(esc_html('Databasefout: ' . (string) $wpdb->last_error));
        }

        return (int) $result;
    }
}
