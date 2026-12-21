# Changelog

## 1.2.0
### Changed
- Replaced the previous basic 14-hour Moon-age calculation with an astronomical crescent-visibility calculation based on the **Odeh criterion**.
- The previous method determined the beginning of the Hijri month using the time difference between astronomical conjunction (new moon) and local sunset, with a fixed 14-hour threshold.
- The new method evaluates crescent visibility using:
  - ARCV (Arc of Vision).
  - ARCL (Arc of Light).
  - Crescent width (W).
  - Moonset lag after local sunset.
  - Estimated best observation time after sunset.
- Implemented Odeh visibility zones:
  - Zone A: Easily visible to the naked eye.
  - Zone B: Visible to the naked eye under suitable conditions.
  - Zone C: Requires optical aid.
  - Zone D: Not visible according to the criterion.
- Added configurable visibility levels:
  - `naked`: Zones A.
  - `possible`: Zones A and B (default).
  - `optical`: Zones A, B and C.
- Improved Hijri month-start calculation with enforcement of the 29/30-day month-length rule (minimum 29 days, maximum 30 days), including 30-day completion (Istikmal) when the selected visibility threshold is not reached.
- Improved correction calculation to handle both sides of the 30-day Hijri month boundary.

## 1.1.1
### Fixed
- Adhan notification: Use `UnknownNotificationException` when a notification is unknown or not due yet, instead of the deprecated `InvalidArgumentException` that made Nextcloud log a warning for every notification of the instance.
- Hijri date: Apply the month adjustment in the prayers table, so the prayers page, the overview and the calendar show the same Hijri date.
- Sun and Moon: Anchor the calculation on the local midnight computed by Nextcloud instead of deriving the UTC offset in Python, fixing sunrise, sunset, moonrise and moonset one day off for timezones above UTC+12:00 (Pacific/Auckland in summer, Tonga, Kiribati, Chatham).
- Sun and Moon: Read the Python result by name instead of by line number, so a change in the script output can no longer shift every value silently.
- Sun and Moon: Return the complete data set when Python is not installed — moon phase name, sun and moon azimuth and altitude — and leave the day length empty instead of `00:00` when the sun does not rise or set.

## 1.1.0
### Changed
- Daily snapshots: Cache complete prayer calculations for each UTC date, with a 24-hour TTL.
- Cache reuse: Calculate only missing dates, batching consecutive dates together.
- No partial overwrites: Store individual DAV events under separate cache keys.
- Query optimization: Remove redundant prayer-calendar query caching while retaining Hijri query caching.
- Correct filtering: Include events that overlap the requested time range, respecting their 10-minute duration.
- DAV compatibility: Fix getChild(), getChildren() and missing-resource handling.
- Cache versioning: Prevent reuse of old, potentially incomplete cache entries.

## 1.0.1
### Fixed
- Auto Adjustment of Hijri Date not working in the background

## 1.0.0
### Added
- New look for APP
- Paryers times with calendar choice for dates
- Add support for Nextcloud 34
### Changed
- Use of nextcloud Vuejs instead of old templates
- Use of json instead of Markdown in the widget

## 0.9.2
### Fixed
- Auto Adjustment of Hijri Date not working in the background

## 0.9.1
### Fixed
- Fix HijriBackground auto adjust

## 0.9.0
### Added
- Add get current location from device
### Changed
- Data storage format standardized to JSON for consistency, reliability, and interoperability.
- Python execution calls updated to use secure, isolated methods (avoiding shell injection risks). 

## 0.8.1
### Fixed
- Add support for Nextcloud 33
- Auto Adjustment of Hijri Date not working

## 0.8.0
### Added
- Add support for Nextcloud 32
- Add support for Nextcloud 31
- Add special date name to hijri calendar
- Add Auto Adjustment of Hijri Date According to Local Observation Capability

## 0.7.2
### Fixed
- Enable Calendar button

## 0.7.1
### Fixed
- Missing js files

## 0.7.0
### Added
- Calendar Inetgration to NextCloud
### Changed
- Update Calculation methods
- Update Notification Message
### Fixed
- Fix crash when empty address

## 0.6.1
### Added
- New Moon date
### Changed
- Sun/Moon infos
### Fixed
- New Address API
- Version string

## 0.6.0
### Added
- Add New main page style and layout
- Support for Nextcloud 28 and 29
### Fixed
- User-Agent error
- Getgeo logger error

## 0.5.0
### Added
- Add Day name in Prayers page
### Changed
- Update js libs

## 0.4.0
### Added
Add the next new moon date to the main page

## 0.3.2
### Fixed
- Fix Moon/Sun Rise/Set after Isha wrong values
- Fix settings name in Controller

### Changed
- Get auto City name from API

## 0.3.1
### Fixed
- Fix Method name error with php 8

## 0.3.0
### Added
-  Adhan notification

### Changed
- More calculation methods

### Fixed
- Fix dark mode color

