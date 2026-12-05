<?php

namespace Tests\Unit;

use App\Services\Events\Canonical;
use Tests\TestCase;

/** Two payloads that mean the same thing compare equal, whatever order their keys came in; lists keep their order. */
class CanonicalTest extends TestCase
{
    public function test_keyed_arrays_are_the_same_in_any_order_of_their_keys_at_every_depth(): void
    {
        $a = ['title' => 'A', 'fields' => [['label' => 'X', 'type' => 'text', 'options' => ['b', 'a']]], 'seats' => 5];
        $b = ['seats' => 5, 'fields' => [['options' => ['b', 'a'], 'type' => 'text', 'label' => 'X']], 'title' => 'A'];

        $this->assertNotSame($a, $b, '=== on arrays reads another order of the keys as another value');
        $this->assertTrue(Canonical::same($a, $b));
        $this->assertSame(Canonical::form($a), Canonical::form($b));
    }

    public function test_a_list_is_in_the_order_it_has_and_a_value_that_differs_is_different(): void
    {
        $this->assertFalse(Canonical::same(['options' => ['a', 'b']], ['options' => ['b', 'a']]));
        $this->assertFalse(Canonical::same(['seats' => 5], ['seats' => 6]));
        $this->assertFalse(Canonical::same(['a' => null], []));
        $this->assertTrue(Canonical::same([], []));
        $this->assertTrue(Canonical::same('x', 'x'));
        $this->assertSame('[]', Canonical::form([]));
    }
}
