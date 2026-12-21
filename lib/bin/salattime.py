#!/usr/bin/env python3
#
#
#    Example Python program for Astronomy Engine:
#    https://github.com/cosinekitty/astronomy
#
#    This program calculates sunrise, sunset, moonrise, and moonset
#    times for an observer at a given latitude and longitude.
#
#    To execute, run the command:

#    python3 salattime.py latitude longitude midnightTime [yyyy-mm-ddThh:mm:ssZ]
#
import sys
sys.dont_write_bytecode = True

import json
import re
import astronomy
from astronomy import Body, Direction, SearchRiseSet, Refraction, Equator, Horizon, SearchMoonPhase


def ParseArgs(args):
    if len(args) not in [5, 6]:
        print('USAGE: {} latitude longitude elevation midnightTime [yyyy-mm-ddThh:mm:ssZ]'.format(args[0]))
        sys.exit(1)
    latitude = float(args[1])
    longitude = float(args[2])
    elevation = float(args[3])
    midTime = astronomy.Time.Parse(args[4])
    if len(args) == 6:
        time = astronomy.Time.Parse(args[5])
    else:
        time = astronomy.Time.Now()
    observer = astronomy.Observer(latitude, longitude, elevation)
    return (observer, time, midTime)

#def QuarterName(quarter):
#    return [
#        'New Moon',
#        'First Quarter',
#        'Full Moon',
#        'Third Quarter'
#    ][quarter]

def FormatTime(time):
    # A body that never rises or sets has no event to report.
    if time is None:
        return None
    return str(time)

def main(args):
    observer, time, midTime = ParseArgs(args)
    sunrise  = SearchRiseSet(Body.Sun,  observer, Direction.Rise, midTime, 1)
    sunset   = SearchRiseSet(Body.Sun,  observer, Direction.Set,  midTime, 1)
    moonrise = SearchRiseSet(Body.Moon, observer, Direction.Rise, midTime, 1)
    moonset  = SearchRiseSet(Body.Moon, observer, Direction.Set,  midTime, 1)

    timeEnd = midTime.AddDays(1)

    mq = astronomy.SearchMoonQuarter(time)
    #print('{} : {}'.format(mq.time, QuarterName(mq.quarter)))
    #print('Moon Phase: {}'.format(QuarterName(mq.quarter-1 if mq.quarter>0 else 3)))
    #print(QuarterName(mq.quarter-1 if mq.quarter>0 else 3))

    # Calculate the Moon's ecliptic phase angle,
    # which ranges from 0 to 360 degrees.
    #   0 degrees = new moon,
    #  90 degrees = first quarter,
    # 180 degrees = full moon,
    # 270 degrees = third quarter.
    phase = astronomy.MoonPhase(time)

    # Calculate the fraction of the Moon's disc
    # that appears illuminated, as seen from the Earth.
    illum = astronomy.Illumination(astronomy.Body.Moon, time)

    #print('BODY           AZ      ALT')
    body_list = [
        ('sun', Body.Sun), ('moon', Body.Moon)
    ]
    positions = {}
    for name, body in body_list:
        equ_ofdate = Equator(body, time, observer, ofdate=True, aberration=True)
        positions[name] = Horizon(time, observer, equ_ofdate.ra, equ_ofdate.dec, Refraction.Normal)

    result = {
        'sunrise': FormatTime(sunrise),
        'sunset': FormatTime(sunset),
        'moonrise': FormatTime(moonrise) if (moonrise and moonrise <= timeEnd) else None,
        'moonset': FormatTime(moonset) if (moonset and moonset <= timeEnd) else None,
        'moon_phase_angle': round(phase, 3),
        'illuminated_percent': round(100.0 * illum.phase_fraction, 2),
        'sun_azimuth': round(positions['sun'].azimuth, 2),
        'sun_altitude': round(positions['sun'].altitude, 2),
        'moon_azimuth': round(positions['moon'].azimuth, 2),
        'moon_altitude': round(positions['moon'].altitude, 2),
        'new_moon': None,
        'next_new_moon': None,
    }

    nextnewmoon = SearchMoonPhase(0, time, 40)
    if nextnewmoon is not None:
        result['new_moon'] = FormatTime(SearchMoonPhase(0, nextnewmoon.AddDays(-40), 20))
        result['next_new_moon'] = FormatTime(nextnewmoon)

    print(json.dumps(result))

    return 0

if __name__ == '__main__':
    sys.exit(main(sys.argv))
