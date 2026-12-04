<?php

namespace App\Enums;

/**
 * How the POS numbers the orders it opens within a shift
 * (setting «order_number_mode»).
 */
enum OrderNumberMode: string
{
    /** 1, 2, 3 … per shift (the original behaviour). */
    case SEQUENTIAL = 'sequential';

    /** A random number that is not repeated within the same shift. */
    case RANDOM = 'random';

    public function label(): string
    {
        return match ($this) {
            self::SEQUENTIAL => 'متسلسل (1، 2، 3 …)',
            self::RANDOM => 'عشوائي (لا يتكرر في الوردية نفسها)',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
