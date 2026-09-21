<?php

declare(strict_types=1);

namespace SmoothEntree\Cache;

interface CacheAdapter
{
    public function name(): string;

    public function isActive(): bool;

    /**
     * Zet de uitsluitingen. Geeft een lege string terug als het gelukt is, of
     * een tekst voor de beheerder als er nog iets handmatig moet gebeuren.
     *
     * @param array<int, string> $paths padfragmenten zonder leidende slash
     */
    public function exclude(array $paths): string;

    /** Cache van een specifieke pagina wissen, bijvoorbeeld na een prijswijziging. */
    public function purgePost(int $postId): void;
}
