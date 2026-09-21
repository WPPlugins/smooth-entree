<?php

declare(strict_types=1);

namespace SmoothEntree\Import;

/**
 * Metavelden uitlezen met een lijstje kandidaat-sleutels.
 *
 * Reden: Event Tickets heeft in de loop van de versies verschillende sleutels
 * gebruikt (_tribe_tpp_, _tec_tc_, RSVP), en welke er op een site staan hangt
 * af van hoe lang die site meegaat. Gokken op een sleutel levert een importer
 * op die het op de ene site doet en op de andere stilletjes niets importeert.
 *
 * Dus: probeer op volgorde, en meld welke sleutel het geworden is zodat het
 * importrapport laat zien waarop het gebaseerd is.
 */
final class MetaReader
{
    /** @var array<string, string> gevonden sleutel per logische naam */
    private array $resolved = [];

    /**
     * @param array<int, string> $candidates
     */
    public function first(int $postId, array $candidates, string $label = ''): ?string
    {
        foreach ($candidates as $key) {
            $value = get_post_meta($postId, $key, true);

            if ('' !== $value && null !== $value && [] !== $value) {
                if ('' !== $label) {
                    $this->resolved[$label] = $key;
                }

                return is_scalar($value) ? (string) $value : (string) wp_json_encode($value);
            }
        }

        return null;
    }

    /**
     * @param array<int, string> $candidates
     * @return array<mixed>|null
     */
    public function firstArray(int $postId, array $candidates, string $label = ''): ?array
    {
        foreach ($candidates as $key) {
            $value = get_post_meta($postId, $key, true);

            if (is_array($value) && [] !== $value) {
                if ('' !== $label) {
                    $this->resolved[$label] = $key;
                }

                return $value;
            }

            if (is_string($value) && '' !== $value) {
                $decoded = json_decode($value, true);
                if (is_array($decoded) && [] !== $decoded) {
                    if ('' !== $label) {
                        $this->resolved[$label] = $key;
                    }

                    return $decoded;
                }

                $unserialized = maybe_unserialize($value);
                if (is_array($unserialized) && [] !== $unserialized) {
                    if ('' !== $label) {
                        $this->resolved[$label] = $key;
                    }

                    return $unserialized;
                }
            }
        }

        return null;
    }

    /** @param array<int, string> $candidates */
    public function firstInt(int $postId, array $candidates, string $label = ''): int
    {
        $value = $this->first($postId, $candidates, $label);

        return null === $value ? 0 : (int) $value;
    }

    public function truthy(int $postId, array $candidates, string $label = ''): bool
    {
        $value = $this->first($postId, $candidates, $label);

        if (null === $value) {
            return false;
        }

        return ! in_array(strtolower($value), ['', '0', 'no', 'false', 'nee'], true);
    }

    /** @return array<string, string> */
    public function resolvedKeys(): array
    {
        return $this->resolved;
    }
}
