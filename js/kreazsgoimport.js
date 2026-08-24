/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

'use strict';

document.addEventListener('DOMContentLoaded', function () {
	document.querySelectorAll('.kreazsgo-select-all').forEach(function (button) {
		button.addEventListener('click', function () {
			var form = button.closest('form');
			if (!form) {
				return;
			}
			form.querySelectorAll('input[name="selected[]"]:not(:disabled)').forEach(function (checkbox) {
				checkbox.checked = true;
				checkbox.dispatchEvent(new Event('change', {bubbles: true}));
			});
		});
	});
});
