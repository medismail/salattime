<?php

/**
 *
 * Salat Time APP (Nextcloud)
 *
 * @author Mohamed-Ismail MEJRI <imejri@hotmail.com>
 *
 * @copyright Copyright (c) 2024 Mohamed-Ismail MEJRI
 *
 * @license GNU Affero General Public License version 3 or any later version
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 *
 */

namespace OCA\SalatTime\DAV;

use OCA\DAV\CalDAV\Integration\ExternalCalendar;
use OCA\DAV\CalDAV\Plugin;
use OCA\SalatTime\AppInfo\Application;
use OCA\SalatTime\Service\CalculationService;
use OCP\ICache;
use OCP\IL10N;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;
use Sabre\DAV\PropPatch;

class Calendar extends ExternalCalendar {
	private const TIME_FORMAT_ISO8601 = 'iso8601';
	private const HOURS_13_TO_SECONDS = 46800;
	private const QUERY_CACHE_TTL_SECONDS = 3300;
	private const EVENT_CACHE_TTL_SECONDS = 86400;
	private const DAY_SNAPSHOT_CACHE_TTL_SECONDS = 86400;
	private const CACHE_SCHEMA_VERSION = 'v2';

	private const prayertimeCalendar = 'prayertime-cal';
	private const hijriCalendar = 'hijri-cal';

	/** @var string */
	private $principalUri;

	/** @var string */
	private $calendarUri;

	/** @var CalculationService */
	private $calculationService;

	/** @var array */
	private $objectData = [];

	/** @var string */
	private $calendarName;

	/** @var string */
	private $calendarColor;

	/** @var ICache */
	private $cache;

	/** @var IL10N */
	private $l10n;

	/** @var string|null */
	private $cachePrefix = null;

	/**
	 * Calendar constructor.
	 *
	 * @param string $principalUri
	 * @param string $calendarUri
	 * @param CalculationService $calculationService
	 * @param ICache $cache
	 * @param IL10N $l
	 */
	public function __construct(string $principalUri, string $calendarUri, CalculationService $calculationService, ICache $cache, IL10N $l) {
		parent::__construct(Application::APP_ID, $calendarUri);

		$this->principalUri = $principalUri;
		$this->calendarUri = $calendarUri;
		$this->calculationService = $calculationService;
		$this->cache = $cache;
		$this->l10n = $l;
		$this->calendarName = $this->getCalendarName($calendarUri);
		$this->calendarColor = $this->getCalendarColor($calendarUri);
	}

	public function propPatch(PropPatch $propPatch) {
		// A backend should provide at least minimum properties.
	}

	public function getProperties($properties) {
		return [
			'{DAV:}displayname' => $this->l10n->t('Salat Time') . ': ' . $this->calendarName,
			'{http://apple.com/ns/ical/}calendar-color' => $this->calendarColor,
			'{' . Plugin::NS_CALDAV . '}supported-calendar-component-set' => new SupportedCalendarComponentSet(['VEVENT']),
		];
	}

	public function getSupportedPrivilegeSet() {
		return null;
	}

	public function setACL(array $acl) {
		throw new \Sabre\DAV\Exception\Forbidden('Setting ACL is not supported on this node');
	}

	public function getACL() {
		return [
			[
				'privilege' => '{DAV:}read',
				'principal' => $this->getOwner(),
				'protected' => true,
			],
			[
				'privilege' => '{DAV:}write-properties',
				'principal' => $this->getOwner(),
				'protected' => true,
			],
			[
				'privilege' => '{DAV:}read',
				'principal' => $this->getOwner() . '/calendar-proxy-write',
				'protected' => true,
			],
			[
				'privilege' => '{DAV:}read',
				'principal' => $this->getOwner() . '/calendar-proxy-read',
				'protected' => true,
			],
		];
	}

	public function getGroup() {
		return [];
	}

	public function getOwner() {
		return $this->principalUri;
	}

	public function calendarQuery(array $filters) {
		$timeRange = $this->extractTimeRange($filters);
		$startDateTime = new \DateTime('now', new \DateTimezone('UTC'));
		$endDateTime = new \DateTime('next year', new \DateTimezone('UTC'));

		if ($timeRange !== null && !empty($timeRange['start'])) {
			$startDateTime->setTimestamp($timeRange['start']->getTimestamp());
		}
		if ($timeRange !== null && !empty($timeRange['end'])) {
			$endDateTime->setTimestamp($timeRange['end']->getTimestamp());
		}

		// Prayer-time queries use complete per-day snapshots. A separate query
		// cache is unnecessary and can become inconsistent with object data.
		if ($this->calendarUri === self::prayertimeCalendar) {
			return $this->getSTCalendarObjectsFromTimeRange($startDateTime, $endDateTime);
		}

		// Keep query caching for the Hijri calendar. Its data is independent of
		// the prayer-time daily snapshots.
		$queryCacheKey = $this->getQueryCacheKey($startDateTime, $endDateTime);
		$cachedQuery = $this->cache->get($queryCacheKey);
		if (is_array($cachedQuery)) {
			return $cachedQuery;
		}

		$co = [];
		if ($this->calendarUri === self::hijriCalendar) {
			$co = $this->getHDCalendarObjectsFromTimeRange($startDateTime, $endDateTime);
		}

		$this->cache->set($queryCacheKey, $co, self::QUERY_CACHE_TTL_SECONDS);
		return $co;
	}

	public function getChildren() {
		$startDateTime = new \DateTime('now', new \DateTimezone('UTC'));
		$endDateTime = clone $startDateTime;
		$endDateTime->modify('+1 year');

		if ($this->calendarUri === self::prayertimeCalendar) {
			$names = $this->getSTCalendarObjectsFromTimeRange($startDateTime, $endDateTime);
		} elseif ($this->calendarUri === self::hijriCalendar) {
			$names = $this->getHDCalendarObjectsFromTimeRange($startDateTime, $endDateTime);
		} else {
			return [];
		}

		$children = [];
		foreach (array_unique($names) as $name) {
			$children[] = $this->getChild($name);
		}

		return $children;
	}

	public function getChild($name) {
		if (!$this->childExists($name)) {
			throw new \Sabre\DAV\Exception\NotFound('Calendar object not found');
		}

		return new CalendarObject($this, $name);
	}

	public function childExists($name) {
		if (preg_match('/^(Fajr|Dhuhr|Asr|Maghrib|Isha)_(\d{8})\.ics$/D', $name, $parts) === 1) {
			$event = $parts[1];
			$date = $parts[2];
		} elseif (preg_match('/^(hijri)_(\d{4}-\d{2}-\d{2})\.ics$/D', $name, $parts) === 1) {
			$event = $parts[1];
			$date = $parts[2];
		} else {
			return false;
		}

		if (isset($this->objectData[$date][$event])) {
			return true;
		}

		$eventData = $this->cache->get($this->getEventCacheKey($name));
		if (!is_array($eventData) || !$this->isValidEventData($eventData)) {
			return false;
		}

		$this->objectData[$date][$event] = $eventData;
		return true;
	}

	public function createFile($name, $data = null) {
		throw new \Sabre\DAV\Exception\Forbidden('This calendar is read-only');
	}

	public function getLastModified() {
		return null;
	}

	public function delete() {
		throw new \Sabre\DAV\Exception\Forbidden('This calendar is read-only');
	}

	public function getEventData(string $date, string $event): array {
		if (!isset($this->objectData[$date][$event])) {
			throw new \Sabre\DAV\Exception\NotFound('Calendar object data not found');
		}

		return $this->objectData[$date][$event];
	}

	/**
	 * Return matching prayer events while keeping complete daily calculation
	 * snapshots in cache. The +/-13 hour extension covers prayer events whose
	 * UTC date differs from the calculation date due to longitude.
	 */
	private function getSTCalendarObjectsFromTimeRange(\DateTime $startDateTime, \DateTime $endDateTime): array {
		$extendStartDateTime = clone $startDateTime;
		$extendEndDateTime = clone $endDateTime;
		$extendStartDateTime->modify('-' . self::HOURS_13_TO_SECONDS . ' seconds');
		$extendEndDateTime->modify('+' . self::HOURS_13_TO_SECONDS . ' seconds');

		// Prayer-time calculations are date-based. Normalize the calculation
		// dates so repeated 15-minute requests reuse exactly the same snapshot.
		$extendStartDateTime->setTime(0, 0, 0);
		$extendEndDateTime->setTime(0, 0, 0);

		$userId = basename($this->principalUri);
		$config = $this->getConfigSettings($userId);
		$timesByDate = $this->getCachedPrayerTimesFromDateRange(
			$userId,
			$extendStartDateTime,
			$extendEndDateTime
		);

		$salawat = [CalculationService::FAJR, 'Dhuhr', 'Asr', 'Maghrib', 'Isha'];
		$salatEndTime = ['Sunrise', 'Asr', 'Maghrib', 'Isha', 'Lastthird'];
		$co = [];

		foreach ($timesByDate as $dayTime) {
			foreach ($salawat as $index => $salat) {
				if (!isset($dayTime[$salat], $dayTime[$salatEndTime[$index]])) {
					continue;
				}

				$eventStart = new \DateTime($dayTime[$salat], new \DateTimezone('UTC'));
				$eventEnd = clone $eventStart;
				$eventEnd->modify('+10 minutes');

				// Generate and cache every prayer, not only the event selected
				// by this particular CalDAV time range.
				$endDate = new \DateTime($dayTime[$salatEndTime[$index]], new \DateTimezone('UTC'));
				$eventName = $this->fillSTCalendarObjectData(
					$salat,
					clone $eventStart,
					$endDate,
					$config
				);

				// RFC 4791 time-range matching is based on event overlap.
				if ($eventStart < $endDateTime && $eventEnd > $startDateTime) {
					$co[] = $eventName;
				}
			}
		}

		$this->updateCache();
		return array_values(array_unique($co));
	}

	/**
	 * Get cached daily prayer calculations and calculate only missing dates.
	 * Missing consecutive dates are calculated in batches to avoid creating a
	 * PrayerTimes instance for every day in a large calendar query.
	 */
	private function getCachedPrayerTimesFromDateRange(string $userId, \DateTime $startDateTime, \DateTime $endDateTime): array {
		$dateRange = new \DatePeriod(
			$startDateTime,
			new \DateInterval('P1D'),
			$endDateTime,
			\DatePeriod::INCLUDE_END_DATE
		);

		$timesByDate = [];
		$missingDates = [];

		foreach ($dateRange as $date) {
			$dateKey = $date->format('Ymd');
			$cachedTimes = $this->cache->get($this->getDaySnapshotCacheKey($dateKey));

			if ($this->isCompletePrayerDay($cachedTimes)) {
				$timesByDate[$dateKey] = $cachedTimes;
			} else {
				$missingDates[] = clone $date;
			}
		}

		$runStart = null;
		$runEnd = null;

		foreach ($missingDates as $date) {
			if ($runStart === null) {
				$runStart = clone $date;
				$runEnd = clone $date;
				continue;
			}

			$nextDate = clone $runEnd;
			$nextDate->modify('+1 day');

			if ($date->format('Ymd') === $nextDate->format('Ymd')) {
				$runEnd = clone $date;
				continue;
			}

			$this->calculateAndCachePrayerDates($userId, $runStart, $runEnd, $timesByDate);
			$runStart = clone $date;
			$runEnd = clone $date;
		}

		if ($runStart !== null && $runEnd !== null) {
			$this->calculateAndCachePrayerDates($userId, $runStart, $runEnd, $timesByDate);
		}

		ksort($timesByDate);
		return $timesByDate;
	}

	private function calculateAndCachePrayerDates(string $userId, \DateTime $startDateTime, \DateTime $endDateTime, array &$timesByDate): void {
		$calculatedDays = $this->calculationService->getPrayerTimesFromDate(
			$userId,
			clone $startDateTime,
			clone $endDateTime,
			self::TIME_FORMAT_ISO8601
		);

		$date = clone $startDateTime;
		foreach ($calculatedDays as $dayTime) {
			$dateKey = $date->format('Ymd');
			if ($this->isCompletePrayerDay($dayTime)) {
				$this->cache->set(
					$this->getDaySnapshotCacheKey($dateKey),
					$dayTime,
					self::DAY_SNAPSHOT_CACHE_TTL_SECONDS
				);
				$timesByDate[$dateKey] = $dayTime;
			}
			$date->modify('+1 day');
		}
	}

	private function isCompletePrayerDay($dayTime): bool {
		if (!is_array($dayTime)) {
			return false;
		}

		$requiredTimes = [
			CalculationService::FAJR,
			'Sunrise',
			'Dhuhr',
			'Asr',
			'Maghrib',
			'Isha',
			'Lastthird',
		];

		foreach ($requiredTimes as $timeName) {
			if (!isset($dayTime[$timeName]) || !is_string($dayTime[$timeName]) || $dayTime[$timeName] === '') {
				return false;
			}
		}

		return true;
	}

	private function isValidEventData(array $eventData): bool {
		$requiredProperties = [
			'DTStart',
			'DTStamp',
			'DTStartValue',
			'Summary',
			'Description',
			'Duration',
			'Transp',
			'Location',
			'Geo',
		];

		foreach ($requiredProperties as $property) {
			if (!array_key_exists($property, $eventData)) {
				return false;
			}
		}

		return true;
	}

	private function fillSTCalendarObjectData(string $salat, \DateTime $eDate, \DateTime $endDate, array $config): string {
		$date = $eDate->format('Ymd');
		$tSalat = $this->l10n->t($salat);

		$this->objectData[$date][$salat] = [
			'DTStart' => $eDate->format('Ymd\THis\Z'),
			'DTStamp' => $eDate->format('Ymd\THis\Z'),
			'DTStartValue' => 'DATE-TIME',
		];

		$endDate->setTimezone(new \DateTimeZone($config['TimeZone']));
		$eDate->setTimezone(new \DateTimeZone($config['TimeZone']));

		$this->objectData[$date][$salat]['Summary'] = $this->l10n->t('Salat %s', [$tSalat]);
		$this->objectData[$date][$salat]['Description'] = $this->l10n->t(
			'The Adhan for salat %1$s is at %2$s, the prayer time ends at %3$s.',
			[
				$tSalat,
				$eDate->format($config['TimeFormat']) . $config['suffixes'][$eDate->format('a')],
				$endDate->format($config['TimeFormat']) . $config['suffixes'][$endDate->format('a')],
			]
		) . chr(0x0D) . chr(0x0A) . $this->l10n->t('Performing prayers is a duty on the believers at the appointed times.');

		$this->objectData[$date][$salat]['Duration'] = 'PT10M';
		$this->objectData[$date][$salat]['Transp'] = 'OPAQUE';
		$this->objectData[$date][$salat]['Location'] = $config['Location'];
		$this->objectData[$date][$salat]['Geo'] = $config['Geo'];

		return "{$salat}_{$date}.ics";
	}

	private function getHDCalendarObjectsFromTimeRange(\DateTime $startDateTime, \DateTime $endDateTime): array {
		$extendStartDateTime = clone $startDateTime;
		$extendEndDateTime = clone $endDateTime;
		$times = $this->calculationService->getHijriDatesFromDate(
			basename($this->principalUri),
			$extendStartDateTime,
			$extendEndDateTime
		);

		$co = [];
		foreach ($times as $dayData) {
			$spday = '';
			if ($dayData[6]) {
				$spday = ' (' . $dayData[6] . ')';
			}
			$co[] = $this->fillHDCalendarObjectData($dayData, $spday);
		}
		$this->updateCache();

		return $co;
	}

	private function fillHDCalendarObjectData(array $eData, string $spday): string {
		$date = explode('T', $eData[0])[0];
		$this->objectData[$date]['hijri'] = [
			'DTStart' => $date,
			'DTStartValue' => 'DATE',
			'DTStamp' => $eData[0],
			'Summary' => $eData[2] . $spday,
			'Description' => $this->l10n->t('Today is: %1$s %2$s %3$s %4$s', [$eData[1], $eData[2], $eData[3], $eData[5]]),
			'Duration' => 'P1D',
			'Transp' => 'TRANSPARENT',
			'Location' => '',
			'Geo' => '',
		];
		return "hijri_{$date}.ics";
	}

	private function getConfigSettings(string $userId): array {
		$pSettings = $this->calculationService->getConfigSettings($userId);
		$timeFormat = $this->getUserTimeFormat($pSettings['format_12_24']);
		return [
			'TimeFormat' => $timeFormat['textFormat_12_24'],
			'suffixes' => $timeFormat['suffixes'],
			'TimeZone' => $pSettings['timezone'],
			'Location' => $pSettings['city'],
			'Geo' => $pSettings['latitude'] . ';' . $pSettings['longitude'],
		];
	}

	public function getUserTimeFormat(string $format_12_24): array {
		if ($format_12_24 == CalculationService::TIME_FORMAT_12H) {
			return [
				'suffixes' => [
					'am' => $this->l10n->t('AM'),
					'pm' => $this->l10n->t('PM'),
				],
				'textFormat_12_24' => 'g:i',
			];
		}

		return [
			'suffixes' => [
				'am' => '',
				'pm' => '',
			],
			'textFormat_12_24' => 'G:i',
		];
	}

	// https://datatracker.ietf.org/doc/html/rfc4791#section-9.7
	private function extractTimeRange(array $filterArray): ?array {
		$timeRange = null;

		if (isset($filterArray['time-range']) && $filterArray['time-range'] !== false) {
			$timeRange = $filterArray['time-range'];
		} else {
			$timeRange = $this->recursiveSearch($filterArray);
		}

		if ($timeRange) {
			return [
				'start' => $timeRange['start'] ?? null,
				'end' => $timeRange['end'] ?? null,
			];
		}

		return null;
	}

	private function recursiveSearch(array $array): ?array {
		foreach ($array as $key => $value) {
			if ($key === 'time-range' && $value !== false) {
				return $value;
			}

			if (is_array($value)) {
				$result = $this->recursiveSearch($value);
				if ($result) {
					return $result;
				}
			}
		}

		return null;
	}

	private function updateCache(): void {
		foreach ($this->objectData as $eventDate => $events) {
			foreach ($events as $event => $eventData) {
				$name = $event . '_' . $eventDate . '.ics';
				$this->cache->set(
					$this->getEventCacheKey($name),
					$eventData,
					self::EVENT_CACHE_TTL_SECONDS
				);
			}
		}
	}

	private function getQueryCacheKey(\DateTime $startDateTime, \DateTime $endDateTime): string {
		return $this->getCachePrefix()
			. '/query/'
			. $startDateTime->format('Ymd\THis\Z')
			. '/'
			. $endDateTime->format('Ymd\THis\Z');
	}

	private function getDaySnapshotCacheKey(string $date): string {
		return $this->getCachePrefix() . '/day/' . $date;
	}

	private function getEventCacheKey(string $name): string {
		return $this->getCachePrefix() . '/event/' . $name;
	}

	private function getCachePrefix(): string {
		if ($this->cachePrefix === null) {
			$userId = basename($this->principalUri);
			$settings = $this->calculationService->getConfigSettings($userId);
			$adjustments = $this->calculationService->getConfigAdjustments($userId);
			$token = substr(hash('sha256', json_encode([
				$settings,
				$adjustments,
				$this->l10n->getLanguageCode(),
			])), 0, 16);

			$this->cachePrefix = self::CACHE_SCHEMA_VERSION . '/'
				. $this->principalUri . '/'
				. $this->calendarUri . '/'
				. $token;
		}

		return $this->cachePrefix;
	}

	private function getCalendarName(string $calendarUri): ?string {
		if ($calendarUri === self::prayertimeCalendar) {
			return $this->l10n->t('Prayer Times');
		} elseif ($calendarUri === self::hijriCalendar) {
			return $this->l10n->t('Hijri Date');
		}
		return null;
	}

	private function getCalendarColor(string $calendarUri): ?string {
		if ($calendarUri === self::prayertimeCalendar) {
			return '#01834b';
		} elseif ($calendarUri === self::hijriCalendar) {
			return '#6b3600';
		}
		return null;
	}
}
