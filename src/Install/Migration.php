<?php

declare(strict_types=1);

namespace SmoothEntree\Install;

interface Migration
{
    public function up(): void;
}
