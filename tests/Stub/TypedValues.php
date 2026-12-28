<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Stub;

use Stringable;

/**
 * One property per kind of value an attribute can resolve to.
 */
final class TypedValues
{
    public mixed $value = null;

    public string $text = 'text';

    public int $number = 7;

    public float $ratio = 1.5;

    public Tier $tier = Tier::Gold;

    public Level $level = Level::Two;

    public Tier $blankTier = Tier::Blank;

    public Stringable $stringable;

    public Stringable $blankStringable;

    public function __construct()
    {
        $this->stringable = new class implements Stringable {
            public function __toString(): string
            {
                return 'from __toString';
            }
        };
        $this->blankStringable = new class implements Stringable {
            public function __toString(): string
            {
                return '';
            }
        };
    }
}
