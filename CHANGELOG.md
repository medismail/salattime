# Changelog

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

