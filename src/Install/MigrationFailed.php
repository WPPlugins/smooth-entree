<?php

declare(strict_types=1);

namespace SmoothEntree\Install;

/**
 * Een migratie die niet gelukt is. De Migrator vangt hem op, noteert de
 * versie dan juist niet, en bewaart de reden voor het beheerscherm. Zo blijft
 * de migratie openstaan en wordt hij bij het volgende bezoek opnieuw
 * geprobeerd, in plaats van dat er een halve database als "klaar" te boek staat.
 */
final class MigrationFailed extends \RuntimeException
{
}
