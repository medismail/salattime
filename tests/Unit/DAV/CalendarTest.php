<?php

namespace OCA\SalatTime\Tests\Unit\DAV;

use DateTime;
use DateTimeZone;
use OCA\SalatTime\DAV\Calendar;
use OCA\SalatTime\DAV\CalendarObject;
use OCA\SalatTime\Service\CalculationService;
use OCP\ICache;
use OCP\IL10N;
use Sabre\DAV\Exception\NotFound;
use Test\TestCase;

class CalendarTest extends TestCase {
	public function testNarrowAndMultiDayQueriesReuseCompleteDailySnapshots(): void {
		$cacheStore = [];
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(
			function ($key) use (&$cacheStore) {
				return $cacheStore[$key] ?? null;
			}
		);
		$cache->method('set')->willReturnCallback(
			function ($key, $value, $ttl = 0) use (&$cacheStore) {
				$cacheStore[$key] = $value;
				return true;
			}
		);

		$settings = [
			'format_12_24' => '24h',
			'timezone' => 'UTC',
			'city' => 'Test City',
			'latitude' => '48.8566',
			'longitude' => '2.3522',
			'elevation' => 0,
			'method' => 'MWL',
		];
		$adjustments = [
			'Day' => '',
			'Fajr' => 0,
			'Dhuhr' => 0,
			'Asr' => 0,
			'Maghrib' => 0,
			'Isha' => 0,
			'NMA' => '0',
		];

		$calculationService = $this->createMock(CalculationService::class);
		$calculationService->method('getConfigSettings')->willReturn($settings);
		$calculationService->method('getConfigAdjustments')->willReturn($adjustments);
		$calculationService->expects($this->exactly(2))
			->method('getPrayerTimesFromDate')
			->willReturnCallback(function ($userId, DateTime $startDate, DateTime $endDate, $dateFormat) {
				$days = [];
				$period = new \DatePeriod(
					$startDate,
					new \DateInterval('P1D'),
					$endDate,
					\DatePeriod::INCLUDE_END_DATE
				);

				foreach ($period as $date) {
					$day = $date->format('Y-m-d');
					$days[] = [
						'Fajr' => $day . 'T05:00:00+00:00',
						'Sunrise' => $day . 'T06:00:00+00:00',
						'Dhuhr' => $day . 'T11:00:00+00:00',
						'Asr' => $day . 'T14:00:00+00:00',
						'Maghrib' => $day . 'T16:00:00+00:00',
						'Isha' => $day . 'T18:00:00+00:00',
						'Lastthird' => $day . 'T22:00:00+00:00',
					];
				}

				return $days;
			});

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(function ($text, $parameters = []) {
			return $text;
		});
		$l10n->method('getLanguageCode')->willReturn('en');

		$calendar = new Calendar(
			'principals/users/testuser',
			'prayertime-cal',
			$calculationService,
			$cache,
			$l10n
		);

		$utc = new DateTimeZone('UTC');

		// The Dhuhr event starts before this interval but overlaps it for five minutes.
		$narrowResults = $calendar->calendarQuery($this->timeRange(
			new DateTime('2026-12-03 11:05:00', $utc),
			new DateTime('2026-12-03 11:15:00', $utc)
		));
		self::assertSame(['Dhuhr_20261203.ics'], $narrowResults);

		// A later full-day query must still see all five events for that day.
		$fullDayResults = $calendar->calendarQuery($this->timeRange(
			new DateTime('2026-12-03 00:00:00', $utc),
			new DateTime('2026-12-04 00:00:00', $utc)
		));
		self::assertSame([
			'Fajr_20261203.ics',
			'Dhuhr_20261203.ics',
			'Asr_20261203.ics',
			'Maghrib_20261203.ics',
			'Isha_20261203.ics',
		], $fullDayResults);

		// Expanding to multiple days reuses cached dates and calculates only the
		// two additional dates in the extended range.
		$multiDayResults = $calendar->calendarQuery($this->timeRange(
			new DateTime('2026-12-03 00:00:00', $utc),
			new DateTime('2026-12-06 00:00:00', $utc)
		));
		self::assertCount(15, $multiDayResults);

		// Resource lookups from a fresh DAV calendar instance must work too.
		$freshCalendar = new Calendar(
			'principals/users/testuser',
			'prayertime-cal',
			$calculationService,
			$cache,
			$l10n
		);
		foreach ($multiDayResults as $name) {
			$resource = $freshCalendar->getChild($name);
			self::assertInstanceOf(CalendarObject::class, $resource);
			self::assertSame($name, $resource->getName());
		}
	}

	public function testUnknownChildThrowsNotFound(): void {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn(null);

		$settings = [
			'format_12_24' => '24h',
			'timezone' => 'UTC',
			'city' => 'Test City',
			'latitude' => '48.8566',
			'longitude' => '2.3522',
			'elevation' => 0,
			'method' => 'MWL',
		];
		$adjustments = [
			'Day' => '',
			'Fajr' => 0,
			'Dhuhr' => 0,
			'Asr' => 0,
			'Maghrib' => 0,
			'Isha' => 0,
			'NMA' => '0',
		];

		$calculationService = $this->createMock(CalculationService::class);
		$calculationService->method('getConfigSettings')->willReturn($settings);
		$calculationService->method('getConfigAdjustments')->willReturn($adjustments);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(function ($text, $parameters = []) {
			return $text;
		});
		$l10n->method('getLanguageCode')->willReturn('en');

		$calendar = new Calendar(
			'principals/users/testuser',
			'prayertime-cal',
			$calculationService,
			$cache,
			$l10n
		);

		$this->expectException(NotFound::class);
		$calendar->getChild('not-a-salat-event.ics');
	}

	private function timeRange(DateTime $start, DateTime $end): array {
		return [
			'name' => 'VCALENDAR',
			'is-not-defined' => false,
			'comp-filters' => [
				[
					'name' => 'VEVENT',
					'is-not-defined' => false,
					'comp-filters' => [],
					'prop-filters' => [],
					'time-range' => [
						'start' => $start,
						'end' => $end,
					],
				],
			],
			'prop-filters' => [],
			'time-range' => false,
		];
	}
}
