<?php

namespace EvoShopDemo\Tests;

use EvoShopDemo\TestUsers;
use PHPUnit\Framework\TestCase;

final class TestUsersTest extends TestCase
{
    public function testListedEmailIsTrustedWhateverTheCase(): void
    {
        self::assertSame('Jana.Test@example.test', TestUsers::trusted('Jana.Test@example.test', ['jana.test@example.test']));
    }

    public function testOthersAndGuestsAreNot(): void
    {
        self::assertNull(TestUsers::trusted('peter@example.test', ['jana.test@example.test']));
        self::assertNull(TestUsers::trusted(null, ['jana.test@example.test']));
        self::assertNull(TestUsers::trusted('', ['']));
        self::assertNull(TestUsers::trusted('jana.test@example.test', []));
    }

    public function testGuestIdIsNeverATestCustomer(): void
    {
        self::assertNull(TestUsers::emailOf(0));
    }
}
