<?php

/**
 *
 * Salat Time APP (Nextcloud)
 *
 * @author Mohamed-Ismail MEJRI <imejri@hotmail.com>
 *
 * @copyright Copyright (c) 2024 Mohamed-Ismail MEJRI
 *
 * @license GNU AGPL version 3 or any later version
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

declare(strict_types=1);

namespace OCA\SalatTime\IslamicNetwork\Hijri;

use DateTime;
use DateTimeZone;
use OCA\SalatTime\Service\CalculationService;
use OCA\SalatTime\Tools\Helper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IL10N;

class HijriBackgroundJob extends TimedJob {
	/** @var CalculationService */
	protected $calculationService;

	/** @var IL10N */
	protected $l10n;

	public function __construct(ITimeFactory $timeFactory,
		CalculationService $calculationService,
		IL10N $l10n) {
		parent::__construct($timeFactory);
		// Run once a day
		$this->setInterval(60 * 60 * 24);

		$this->calculationService = $calculationService;
		$this->l10n = $l10n;
	}

	protected function run($arguments) {
		$this->updateHijriDate();
	}

	/**
	 * update salat time Hijri Date
	 */
	protected function updateHijriDate() {
		if (Helper::pythonInstalled(null, $this->calculationService->getAppDataFolder())) {
			$uids = $this->calculationService->getAllUserAutoHijriDate();
			foreach ($uids as $uid) {
				$this->updateUserHijriDate($uid);
			}
		}
	}

	/**
	 * update salat time User Hijri Date
	 */
	protected function updateUserHijriDate($uid) {
		$adjustments = $this->calculationService->getConfigAdjustments($uid);
		$date = new DateTime('', new DateTimeZone('UTC'));
		$curtime = $date->getTimestamp();
		$hijri = new HijriDate($curtime, $this->l10n);
		$nmaValue = (int)($adjustments['NMA'] ?? 0);
		$nma = $nmaValue % 15;
		$method = intdiv($nmaValue, 15);
		$hijri->tune($adjustments['Day'], $nma);
		if ($hijri->get_day() == 29) {
			$output = null;
			$retval = null;
			$date = new DateTime('today +1 day', new DateTimeZone('UTC'));
			$p_settings = $this->calculationService->getConfigSettings($uid);
			$pythonPath = Helper::getPythonBinaryPath(null, $this->calculationService->getAppDataFolder());
			if ($pythonPath === null) {
				return;
			}
			Helper::runPythonScriptProcOpen(__DIR__ . '/../../bin/hijriadjust.py', [
				(float)$p_settings['latitude'],
				(float)$p_settings['longitude'],
				(float)$p_settings['elevation'],
				$date->format('Y-m-d\TH:i:s.u\Z'),
				30,
				'--timezone=' . $p_settings['timezone'],
			], $output, $retval, $pythonPath);
			if ($retval !== 0 || !isset($output[0])) {
				return;
			}
			$adjust = (int)$output[0];
			$curtime = $date->getTimestamp();
			$hijri = new HijriDate($curtime, $this->l10n);
			$hijri->tune($adjustments['Day'], $nma);
			if (($adjust == 0) && ($hijri->get_day() == 1)) {
				$adjustments['NMA'] = -$hijri->get_month() - 15 * $method;
				$this->calculationService->setConfigAdjustments($uid, $adjustments);
			} elseif (($adjust == 1) && ($hijri->get_day() == 30)) {
				$adjustments['NMA'] = $hijri->get_month() + 15 * $method;
				$this->calculationService->setConfigAdjustments($uid, $adjustments);
			}
		} elseif ($hijri->get_day() == 1) {
			if ($nma == $hijri->get_month()) {
				$adjustments['Day'] = $adjustments['Day'] + 1;
				$adjustments['NMA'] = 15 * ($method + 1);
				$this->calculationService->setConfigAdjustments($uid, $adjustments);
			} elseif ($nma == -$hijri->get_month()) {
				$adjustments['Day'] = $adjustments['Day'] - 1;
				$adjustments['NMA'] = 15 * ($method + 1);
				$this->calculationService->setConfigAdjustments($uid, $adjustments);
			}
		}
	}
}
