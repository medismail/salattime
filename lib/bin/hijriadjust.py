#!/usr/bin/env python3
"""Location-aware Hijri day correction using the Odeh crescent visibility criterion.

The command-line positional interface and one-integer stdout output are retained:

    python hijri_adjust.py LATITUDE LONGITUDE ELEVATION HIJRI_DAY
    python hijri_adjust.py LATITUDE LONGITUDE ELEVATION ISO_TIMESTAMP HIJRI_DAY

Required option:
    --timezone TIMEZONE
        Explicit timezone. Supports IANA names (Europe/Paris, Asia/Dubai),
        UTC, and fixed offsets (+01:00, +0200, -05:00).

Optional arguments:
    --visibility possible    naked | possible | optical (default: possible)
    --verbose                Send calculation details to stderr; stdout stays numeric.

The returned integer is the shortest signed correction on a 30-day Hijri cycle.
A value of 0 means no correction is proposed or the wrapped correction is outside
the legacy accepted range (-3 through +4).

This is an astronomical prediction, not a religious ruling or a guarantee of an
actual sighting. See the accompanying explanation before adopting it as a calendar.
"""

from __future__ import annotations

import argparse
import math
import sys
import re
from dataclasses import dataclass, replace
from datetime import date, datetime, time as datetime_time, timedelta, timezone, tzinfo
from typing import List, Optional, Sequence, Tuple
from zoneinfo import ZoneInfo, ZoneInfoNotFoundError

sys.dont_write_bytecode = True

try:
    import astronomy
except ImportError:  # Give a useful installation message from main().
    astronomy = None  # type: ignore[assignment]

UTC = timezone.utc

# Physical / algorithm constants.
AU_KM = 149_597_870.7
MOON_RADIUS_KM = 1_737.4
SYNODIC_SEARCH_DAYS = 35.0  # Longer than one synodic month.
NEW_MOON_LOOKBACK_DAYS = 105
NEW_MOON_LOOKAHEAD_DAYS = 8
SUNSET_SEARCH_DAYS = 4.0
MAX_SUNSETS_PER_LUNATION = 4
MAX_MOON_LAG_HOURS = 24.0

# Odeh criterion thresholds (V is dimensionless, ARCV in degrees, W in arcminutes).
ODEH_NAKED_EYE = 5.65
ODEH_POSSIBLE = 2.0
ODEH_OPTICAL_AID = -0.96

# Preserve the useful output window of the original program:
# print corrections -3..+4; otherwise print 0.
MIN_PRINTED_CORRECTION = -3
MAX_PRINTED_CORRECTION = 4


class CalculationError(RuntimeError):
    """An expected failure in location, time-zone, or astronomical calculation."""


@dataclass(frozen=True)
class Visibility:
    value: Optional[float]
    zone: str
    arcv_deg: Optional[float]
    arcl_deg: Optional[float]
    crescent_width_arcmin: Optional[float]
    lag_minutes: Optional[float]
    reason: str

    def passes(self, requested_level: str) -> bool:
        if self.value is None:
            return False
        threshold = {
            "naked": ODEH_NAKED_EYE,
            "possible": ODEH_POSSIBLE,
            "optical": ODEH_OPTICAL_AID,
        }[requested_level]
        return self.value >= threshold


@dataclass(frozen=True)
class MonthStart:
    conjunction_utc: datetime
    first_day_local: date
    sunset_utc: Optional[datetime]
    visibility: Optional[Visibility]
    method: str


def _finite_float(value: str, name: str) -> float:
    try:
        number = float(value)
    except ValueError as exc:
        raise argparse.ArgumentTypeError(f"{name} must be a number") from exc
    if not math.isfinite(number):
        raise argparse.ArgumentTypeError(f"{name} must be finite")
    return number


def _parse_timestamp(value: str) -> datetime:
    """Parse an ISO-8601 timestamp that includes Z or an explicit UTC offset."""
    normalized = value[:-1] + "+00:00" if value.endswith(("Z", "z")) else value
    try:
        parsed = datetime.fromisoformat(normalized)
    except ValueError as exc:
        raise CalculationError(
            "timestamp must be ISO-8601, e.g. 2026-12-17T12:30:00Z"
        ) from exc
    if parsed.tzinfo is None or parsed.utcoffset() is None:
        raise CalculationError(
            "timestamp must include a timezone: use Z or an offset such as +01:00"
        )
    return parsed.astimezone(UTC)


def _resolve_timezone(
    latitude: float,
    longitude: float,
    override: Optional[str]
) -> Tuple[tzinfo, str]:

    # Coordinates are deliberately ignored.
    del latitude, longitude

    if not override or not override.strip():
        raise CalculationError(
            "Timezone is required. Pass --timezone Europe/Paris or UTC."
        )

    timezone_name = override.strip()

    # UTC aliases
    if timezone_name.upper() in ("UTC", "GMT", "Z", "ETC/UTC"):
        return timezone.utc, "UTC"

    # Support PHP fixed offsets: +01:00, +0200, -05:00
    match = re.fullmatch(
        r"([+-]?)(\d{2}):?(\d{2})",
        timezone_name
    )

    if match:
        sign = -1 if match.group(1) == "-" else 1
        hours = int(match.group(2))
        minutes = int(match.group(3))

        if hours > 23 or minutes > 59:
            raise CalculationError(
                f"Invalid timezone offset: {timezone_name!r}"
            )

        offset = timedelta(
            minutes=sign * (hours * 60 + minutes)
        )

        return timezone(offset, name=timezone_name), timezone_name

    # IANA timezone
    try:
        return ZoneInfo(timezone_name), timezone_name

    except ZoneInfoNotFoundError as exc:
        raise CalculationError(
            f"Unknown or unavailable timezone: {timezone_name!r}. "
            "Use an IANA timezone such as Europe/Paris, "
            "Asia/Dubai or America/New_York."
        ) from exc


def _to_astronomy_time(dt: datetime):
    """Convert an aware datetime to Astronomy Engine's UTC Time object."""
    utc_dt = dt.astimezone(UTC)
    seconds = utc_dt.second + utc_dt.microsecond / 1_000_000.0
    return astronomy.Time.Make(
        utc_dt.year, utc_dt.month, utc_dt.day,
        utc_dt.hour, utc_dt.minute, seconds,
    )


def _utc_datetime(astro_time) -> datetime:
    result = astro_time.Utc()
    if result.tzinfo is None:
        return result.replace(tzinfo=UTC)
    return result.astimezone(UTC)


def _moon_semidiameter_degrees(moon_equatorial) -> float:
    distance_km = moon_equatorial.dist * AU_KM
    if distance_km <= MOON_RADIUS_KM:
        raise CalculationError("astronomy engine returned an invalid Moon distance")
    return math.degrees(math.asin(MOON_RADIUS_KM / distance_km))


def _odeh_visibility(observer, sunset_time) -> Visibility:
    """Evaluate Odeh V at the predicted best time after local sunset.

    Odeh uses topocentric, airless ARCV and topocentric crescent width W.
    Best time is approximated by Tb = sunset + (4/9) * Moon lag.
    """
    moon_at_sunset = astronomy.Equator(
        astronomy.Body.Moon, sunset_time, observer, True, True
    )
    moon_horizon = astronomy.Horizon(
        sunset_time, observer, moon_at_sunset.ra, moon_at_sunset.dec,
        astronomy.Refraction.Normal,
    )
    moon_semidiameter = _moon_semidiameter_degrees(moon_at_sunset)

    # No usable crescent if even the Moon's apparent upper limb is below the
    # refracted horizon at sunset.
    if moon_horizon.altitude + moon_semidiameter <= 0.0:
        return Visibility(
            None, "D", None, None, None, None,
            "Moon's upper limb is below the apparent horizon at sunset",
        )

    moonset_time = astronomy.SearchRiseSet(
        astronomy.Body.Moon,
        observer,
        astronomy.Direction.Set,
        sunset_time,
        1.0,
    )
    if moonset_time is None:
        return Visibility(
            None, "D", None, None, None, None,
            "no Moon-set event found within one day after sunset",
        )

    lag_seconds = (
        _utc_datetime(moonset_time) - _utc_datetime(sunset_time)
    ).total_seconds()
    lag_hours = lag_seconds / 3600.0
    if lag_hours <= 0.0 or lag_hours > MAX_MOON_LAG_HOURS:
        return Visibility(
            None, "D", None, None, None, lag_hours * 60.0,
            "Moon does not set within 24 hours after sunset",
        )

    lag_days = lag_seconds / 86_400.0
    best_time = sunset_time.AddDays((4.0 / 9.0) * lag_days)

    moon = astronomy.Equator(
        astronomy.Body.Moon, best_time, observer, True, True
    )
    sun = astronomy.Equator(
        astronomy.Body.Sun, best_time, observer, True, True
    )

    moon_airless = astronomy.Horizon(
        best_time, observer, moon.ra, moon.dec, astronomy.Refraction.Airless
    )
    sun_airless = astronomy.Horizon(
        best_time, observer, sun.ra, sun.dec, astronomy.Refraction.Airless
    )

    # ARCV = topocentric, airless altitude difference in degrees.
    arcv = moon_airless.altitude - sun_airless.altitude

    # ARCL is topocentric elongation. The crescent width W is in arcminutes.
    arcl = astronomy.AngleBetween(moon.vec, sun.vec)
    semi_arcmin = _moon_semidiameter_degrees(moon) * 60.0
    width_arcmin = semi_arcmin * (1.0 - math.cos(math.radians(arcl)))

    value = arcv - (
        -0.1018 * width_arcmin ** 3
        + 0.7319 * width_arcmin ** 2
        - 6.3226 * width_arcmin
        + 7.1651
    )

    if value >= ODEH_NAKED_EYE:
        zone = "A"
    elif value >= ODEH_POSSIBLE:
        zone = "B"
    elif value >= ODEH_OPTICAL_AID:
        zone = "C"
    else:
        zone = "D"

    return Visibility(
        value=value,
        zone=zone,
        arcv_deg=arcv,
        arcl_deg=arcl,
        crescent_width_arcmin=width_arcmin,
        lag_minutes=lag_seconds / 60.0,
        reason="Odeh topocentric ARCV/width calculation",
    )


def _find_new_moons(reference_date: date, tz: tzinfo) -> List[object]:
    """Return new moons bracketing the reference date (UTC event times)."""
    local_midnight = datetime.combine(
        reference_date, datetime_time.min, tzinfo=tz
    )
    reference_midnight_utc = local_midnight.astimezone(UTC)
    search_start_utc = reference_midnight_utc - timedelta(
        days=NEW_MOON_LOOKBACK_DAYS
    )
    search_end_utc = reference_midnight_utc + timedelta(
        days=NEW_MOON_LOOKAHEAD_DAYS
    )

    cursor = _to_astronomy_time(search_start_utc)
    events: List[object] = []

    # 5 iterations cover the look-back interval plus a nearby upcoming lunation.
    for _ in range(5):
        new_moon = astronomy.SearchMoonPhase(
            0.0, cursor, SYNODIC_SEARCH_DAYS
        )
        if new_moon is None:
            break
        event_utc = _utc_datetime(new_moon)
        if event_utc > search_end_utc:
            break
        events.append(new_moon)
        # Move the cursor slightly beyond the event to avoid finding it again.
        cursor = new_moon.AddDays(1.0 / 1440.0)

    if not events:
        raise CalculationError(
            "could not find a new moon in the search interval; check date and ephemeris"
        )

    # Keep three preceding conjunctions so a 30-day completion can still be
    # anchored when the immediately preceding lunation itself has no qualifying
    # visibility evening. Include the first conjunction after local midnight
    # for a clean month-boundary transition.
    past = [event for event in events if _utc_datetime(event) < reference_midnight_utc]
    future = [event for event in events if _utc_datetime(event) >= reference_midnight_utc]
    selected = past[-3:] + future[:1]
    if not selected:
        raise CalculationError("no relevant new moon found around the reference date")
    return selected


def _evaluate_lunation(new_moon, observer, tz: tzinfo, level: str) -> MonthStart:
    """Find the first sunset after conjunction meeting the selected Odeh level."""
    sunset = astronomy.SearchRiseSet(
        astronomy.Body.Sun,
        observer,
        astronomy.Direction.Set,
        new_moon,
        SUNSET_SEARCH_DAYS,
    )
    if sunset is None:
        raise CalculationError(
            "no local sunset found within four days after a new moon; "
            "a local sunset-based calendar cannot be calculated reliably here"
        )

    last_visibility: Optional[Visibility] = None
    for night_index in range(MAX_SUNSETS_PER_LUNATION):
        last_visibility = _odeh_visibility(observer, sunset)
        if last_visibility.passes(level):
            sunset_utc = _utc_datetime(sunset)
            sunset_local_date = sunset_utc.astimezone(tz).date()
            return MonthStart(
                conjunction_utc=_utc_datetime(new_moon),
                first_day_local=sunset_local_date + timedelta(days=1),
                sunset_utc=sunset_utc,
                visibility=last_visibility,
                method=f"Odeh Zone {last_visibility.zone}",
            )

        if night_index + 1 >= MAX_SUNSETS_PER_LUNATION:
            break

        # Start the next search after the following local night has begun.
        # SearchRiseSet itself handles the actual interval between sunsets.
        sunset = astronomy.SearchRiseSet(
            astronomy.Body.Sun,
            observer,
            astronomy.Direction.Set,
            sunset.AddDays(0.5),
            3.0,
        )
        if sunset is None:
            break

    # The caller applies the Islamic 29/30-day month-length rule using the
    # previous month start. No artificial visibility date is invented here.
    return MonthStart(
        conjunction_utc=_utc_datetime(new_moon),
        first_day_local=date.min,
        sunset_utc=None,
        visibility=last_visibility,
        method="Odeh threshold not reached in the tested evenings",
    )


def _normalise_month_starts(candidates: Sequence[MonthStart]) -> List[MonthStart]:
    """Enforce the 29/30-day length of a Hijri month between detected starts.

    If visibility predicts a start less than 29 days after the previous start,
    day 29 is retained as the earliest possible start. If visibility predicts a
    later start, the month is completed at 30 days (istikmal).
    """
    ordered = sorted(candidates, key=lambda item: item.conjunction_utc)
    normalised: List[MonthStart] = []

    for candidate in ordered:
        # date.min marks a lunation for which the selected visibility threshold
        # was not reached during the tested evenings.
        if candidate.first_day_local == date.min:
            if not normalised:
                continue
            effective_date = normalised[-1].first_day_local + timedelta(days=30)
            normalised.append(
                replace(
                    candidate,
                    first_day_local=effective_date,
                    method="30-day completion (istikmal)",
                )
            )
            continue

        if not normalised:
            normalised.append(candidate)
            continue

        previous_date = normalised[-1].first_day_local
        gap = (candidate.first_day_local - previous_date).days
        if gap < 29:
            effective_date = previous_date + timedelta(days=29)
            adjusted = replace(
                candidate,
                first_day_local=effective_date,
                method=candidate.method + "; adjusted to minimum 29-day month",
            )
        elif gap > 30:
            effective_date = previous_date + timedelta(days=30)
            adjusted = replace(
                candidate,
                first_day_local=effective_date,
                method="30-day completion (istikmal)",
            )
        else:
            adjusted = candidate
        normalised.append(adjusted)

    if not normalised:
        raise CalculationError(
            "no usable month start could be calculated; this location may have no "
            "sunset near the relevant conjunctions"
        )
    return normalised


def _predicted_hijri_day(reference_date: date, observer, tz: tzinfo, level: str,
                         verbose: bool = False) -> int:
    new_moons = _find_new_moons(reference_date, tz)
    candidates: List[MonthStart] = []

    for new_moon in new_moons:
        candidate = _evaluate_lunation(new_moon, observer, tz, level)
        candidates.append(candidate)

    month_starts = _normalise_month_starts(candidates)
    eligible = [item for item in month_starts if item.first_day_local <= reference_date]
    if not eligible:
        raise CalculationError(
            "the search did not produce a Hijri month start on or before the reference date"
        )

    current_month = eligible[-1]
    hijri_day = (reference_date - current_month.first_day_local).days + 1
    if not 1 <= hijri_day <= 30:
        raise CalculationError(
            f"calculated Hijri day {hijri_day} is outside 1..30; "
            "try a different visibility level or check the location/timezone"
        )

    if verbose:
        print(f"Timezone: {getattr(tz, 'key', str(tz))}", file=sys.stderr)
        print(f"Reference local date: {reference_date.isoformat()}", file=sys.stderr)
        print(f"Visibility level: {level}", file=sys.stderr)
        print("Lunar month candidates:", file=sys.stderr)
        for item in month_starts:
            visibility = item.visibility
            if visibility and visibility.value is not None:
                detail = (
                    f"V={visibility.value:.2f}, Zone {visibility.zone}, "
                    f"ARCV={visibility.arcv_deg:.2f}°, "
                    f"W={visibility.crescent_width_arcmin:.3f}′"
                )
            elif visibility:
                detail = visibility.reason
            else:
                detail = "visibility not calculated"
            print(
                f"  conjunction={item.conjunction_utc.isoformat()}  "
                f"first_day={item.first_day_local.isoformat()}  "
                f"method={item.method}  {detail}",
                file=sys.stderr,
            )
        print(
            f"Predicted Hijri day: {hijri_day} "
            f"(month began {current_month.first_day_local.isoformat()})",
            file=sys.stderr,
        )

    return hijri_day


def _calculate_correction(predicted_day: int, supplied_day: int) -> int:
    """Return the shortest signed day difference on a 30-day Hijri cycle.

    This handles both sides of the month boundary. For example, predicted day
    30 versus supplied day 1 is -1, while predicted day 1 versus supplied day 30
    is +1. The legacy output window is then applied to that wrapped difference.
    """
    if not 1 <= predicted_day <= 30 or not 1 <= supplied_day <= 30:
        raise ValueError("Hijri days must be integers from 1 to 30")

    correction = predicted_day - supplied_day
    if correction > 15:
        correction -= 30
    elif correction < -15:
        correction += 30

    if MIN_PRINTED_CORRECTION <= correction <= MAX_PRINTED_CORRECTION:
        return correction
    return 0


def _parse_cli(argv: Optional[Sequence[str]] = None):
    parser = argparse.ArgumentParser(
        description=(
            "Calculate a local Hijri-day correction from astronomical new moon "
            "and crescent visibility. Prints exactly one integer to stdout."
        ),
        epilog=(
            "Examples:\n"
            "  %(prog)s 48.8566 2.3522 35 10\n"
            "  %(prog)s 48.8566 2.3522 35 2026-12-17T12:00:00Z 10\n"
            "  %(prog)s 48.8566 2.3522 35 10 --timezone Europe/Paris --verbose"
        ),
        formatter_class=argparse.RawDescriptionHelpFormatter,
    )
    parser.add_argument(
        "values", nargs="+", metavar="ARG",
        help="LAT LON ELEV HIJRI_DAY, or LAT LON ELEV ISO_TIMESTAMP HIJRI_DAY",
    )
    parser.add_argument(
        "--timezone",
        required=True,
        help=(
            "Required local timezone. Accepts IANA names "
            "(Europe/Paris, Asia/Dubai), UTC, or fixed offsets "
            "(+01:00, +0200, -05:00)."
        )
    )
    parser.add_argument(
        "--visibility", choices=("naked", "possible", "optical"),
        default="possible",
        help=(
            "Odeh visibility threshold: naked=Zone A; possible=Zones A/B; "
            "optical=Zones A/B/C (default: possible)"
        ),
    )
    parser.add_argument(
        "--verbose", action="store_true",
        help="write calculation diagnostics to stderr",
    )

    args = parser.parse_args(argv)
    if len(args.values) not in (4, 5):
        parser.error(
            "expected 4 positional values (LAT LON ELEV HIJRI_DAY) or 5 "
            "(LAT LON ELEV ISO_TIMESTAMP HIJRI_DAY)"
        )

    try:
        latitude = _finite_float(args.values[0], "latitude")
        longitude = _finite_float(args.values[1], "longitude")
        elevation = _finite_float(args.values[2], "elevation")
        if len(args.values) == 4:
            timestamp_text = None
            hijri_day_text = args.values[3]
        else:
            timestamp_text = args.values[3]
            hijri_day_text = args.values[4]
        hijri_day = int(hijri_day_text)
    except (argparse.ArgumentTypeError, ValueError) as exc:
        parser.error(str(exc))

    if not -90.0 <= latitude <= 90.0:
        parser.error("latitude must be between -90 and +90 degrees")
    if not -180.0 <= longitude <= 180.0:
        parser.error("longitude must be between -180 and +180 degrees (east positive)")
    if not -500.0 <= elevation <= 10_000.0:
        parser.error("elevation must be between -500 and 10,000 metres")
    if not 1 <= hijri_day <= 30:
        parser.error("hijri_day must be an integer from 1 to 30")

    return parser, args, latitude, longitude, elevation, timestamp_text, hijri_day


def main(argv: Optional[Sequence[str]] = None) -> int:
    parser, args, latitude, longitude, elevation, timestamp_text, hijri_day = _parse_cli(argv)

    if astronomy is None:
        parser.error(
            "the astronomy-engine package is missing; install dependencies with "
            "'python -m pip install -r requirements.txt'"
        )

    try:
        tz, _ = _resolve_timezone(latitude, longitude, args.timezone)
        if timestamp_text is None:
            reference_utc = datetime.now(UTC)
        else:
            reference_utc = _parse_timestamp(timestamp_text)
        reference_local_date = reference_utc.astimezone(tz).date()

        observer = astronomy.Observer(latitude, longitude, elevation)
        predicted_day = _predicted_hijri_day(
            reference_local_date,
            observer,
            tz,
            args.visibility,
            args.verbose,
        )
        correction = _calculate_correction(predicted_day, hijri_day)

        if args.verbose:
            print(f"Supplied Hijri day: {hijri_day}", file=sys.stderr)
            print(f"Correction to print: {correction}", file=sys.stderr)

        # The stdout contract intentionally remains a single integer.
        print(correction)
        return 0

    except (CalculationError, ZoneInfoNotFoundError, ValueError, OverflowError) as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        return 2
    except Exception as exc:
        # Astronomy libraries may raise their own exception types. Keep their
        # details for diagnostics, but avoid an unhelpful Python traceback.
        print(f"ERROR: astronomical calculation failed: {exc}", file=sys.stderr)
        return 2


if __name__ == "__main__":
    raise SystemExit(main())
