<?php

namespace Tests\Unit;

use App\Models\CompanyEvent;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * An event's days as the model reads them: when each starts (the event's own wall clock), how many seats each has, when the
 * sign-up form closes by itself and when the event is over. Built from attributes only, with no database: the helpers read a
 * row from before days existed (nothing set) as one day, too.
 */
class CompanyEventScheduleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-05 12:00', 'Asia/Manila')->utc());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function event(array $attributes = []): CompanyEvent
    {
        return (new CompanyEvent)->forceFill($attributes + ['starts_at' => '2026-12-05 10:00:00', 'timezone' => 'Asia/Manila']);
    }

    private function local(?Carbon $at, string $zone = 'Asia/Manila'): ?string
    {
        return $at?->clone()->setTimezone($zone)->format('Y-m-d H:i');
    }

    public function test_a_row_from_before_days_existed_is_one_day_with_the_events_seats(): void
    {
        $event = $this->event(['capacity' => 30]);

        $this->assertSame(1, $event->dayCount());
        $this->assertSame('2026-12-05 18:00', $this->local($event->dayStart(1)));
        $this->assertSame('2026-12-05 18:00', $this->local($event->lastDayStart()));
        $this->assertSame(30, $event->seatLimit(1));
        $this->assertNull($this->event()->seatLimit(1));
    }

    public function test_each_day_starts_the_next_calendar_day_at_its_own_time_or_the_first_days(): void
    {
        $event = $this->event(['event_days' => 3, 'day_times' => [null, '09:30', null]]);

        $this->assertSame(
            ['2026-12-05 18:00', '2026-12-06 09:30', '2026-12-07 18:00'],
            array_map(fn (int $day): ?string => $this->local($event->dayStart($day)), [1, 2, 3]),
        );
        $this->assertSame('2026-12-07 18:00', $this->local($event->lastDayStart()));
    }

    public function test_the_days_are_read_on_the_events_own_clock_across_a_change_of_clocks(): void
    {
        // New York changes its clocks on 2027-03-14: the second day at 09:00 is still 09:00 there, not an hour off.
        $event = $this->event(['starts_at' => '2027-03-13 14:00:00', 'timezone' => 'America/New_York', 'event_days' => 2, 'day_times' => [null, '09:00']]);

        $this->assertSame('2027-03-13 09:00', $this->local($event->dayStart(1), 'America/New_York'));
        $this->assertSame('2027-03-14 09:00', $this->local($event->dayStart(2), 'America/New_York'));

        // A zone PHP does not know is read as Manila's.
        $odd = $this->event(['timezone' => 'Not/AZone', 'event_days' => 2]);
        $this->assertSame('2026-12-06 18:00', $this->local($odd->dayStart(2)));
    }

    public function test_a_days_seats_are_its_own_else_the_events_and_an_event_of_one_day_ignores_the_lists(): void
    {
        $three = $this->event(['event_days' => 3, 'capacity' => 100, 'day_seats' => [null, 40, 25]]);
        $this->assertSame([100, 40, 25], [$three->seatLimit(1), $three->seatLimit(2), $three->seatLimit(3)]);

        $unlimited = $this->event(['event_days' => 3, 'capacity' => null, 'day_seats' => [10, null, null]]);
        $this->assertSame([10, null, null], [$unlimited->seatLimit(1), $unlimited->seatLimit(2), $unlimited->seatLimit(3)]);

        $one = $this->event(['event_days' => 1, 'capacity' => 100, 'day_seats' => [5]]);
        $this->assertSame(100, $one->seatLimit(1));
    }

    public function test_the_form_closes_a_day_after_the_last_day_starts_or_when_the_event_ends_if_later(): void
    {
        $plain = $this->event(['registration_open' => true]);
        $this->assertSame('2026-12-06 18:00', $this->local($plain->registrationClosesAt()));

        $three = $this->event(['registration_open' => true, 'event_days' => 3]);
        $this->assertSame('2026-12-08 18:00', $this->local($three->registrationClosesAt()));

        $ends = $this->event(['registration_open' => true, 'ends_at' => '2026-12-12 10:00:00']);
        $this->assertSame('2026-12-12 18:00', $this->local($ends->registrationClosesAt()));

        $early = $this->event(['registration_open' => true, 'ends_at' => '2026-12-05 12:00:00']);
        $this->assertSame('2026-12-06 18:00', $this->local($early->registrationClosesAt()), 'an end before that does not close it sooner');
    }

    public function test_it_accepts_sign_ups_until_the_close_and_only_while_the_switch_is_on(): void
    {
        $event = $this->event(['registration_open' => true]);

        $this->assertTrue($event->acceptsRegistrations());

        Carbon::setTestNow(Carbon::parse('2026-12-06 17:59', 'Asia/Manila')->utc());
        $this->assertTrue($event->acceptsRegistrations());

        Carbon::setTestNow(Carbon::parse('2026-12-06 18:00', 'Asia/Manila')->utc());
        $this->assertFalse($event->acceptsRegistrations());

        Carbon::setTestNow(Carbon::parse('2026-12-05 12:00', 'Asia/Manila')->utc());
        $this->assertFalse($this->event(['registration_open' => false])->acceptsRegistrations());
    }

    public function test_it_is_over_at_its_end_or_when_it_has_none_when_its_last_day_has_started(): void
    {
        // Now is 12:00 on Dec 5 in Manila; the event starts at 18:00.
        $this->assertFalse($this->event()->isPast());
        $this->assertTrue($this->event(['starts_at' => '2026-12-05 02:00:00'])->isPast());
        $this->assertFalse($this->event(['starts_at' => '2026-12-05 02:00:00', 'ends_at' => '2026-12-05 11:00:00'])->isPast());
        $this->assertFalse($this->event(['starts_at' => '2026-12-04 02:00:00', 'event_days' => 3])->isPast(), 'the last day is still ahead');
        $this->assertTrue($this->event(['starts_at' => '2026-12-02 02:00:00', 'event_days' => 3])->isPast());
    }
}
