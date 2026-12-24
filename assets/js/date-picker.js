/**
 * Date fields: calendar systems and the Checkflow date picker.
 *
 * The submitted value is always the standard ISO date (YYYY-MM-DD). Other
 * calendars convert a stored date only for display and for picking.
 */
( function () {
	'use strict';

	var data = ( window.CheckflowData && window.CheckflowData.date ) || {};
	var NUMERALS = data.numerals || {};
	var WEEK_DAYS = { sunday: 0, monday: 1, tuesday: 2, wednesday: 3, thursday: 4, friday: 5, saturday: 6 };
	var DEFAULT_WEEK = [ 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat' ];
	var LUNAR = [
		0x04bd8, 0x04ae0, 0x0a570, 0x054d5, 0x0d260, 0x0d950, 0x16554, 0x056a0, 0x09ad0, 0x055d2,
		0x04ae0, 0x0a5b6, 0x0a4d0, 0x0d250, 0x1d255, 0x0b540, 0x0d6a0, 0x0ada2, 0x095b0, 0x14977,
		0x04970, 0x0a4b0, 0x0b4b5, 0x06a50, 0x06d40, 0x1ab54, 0x02b60, 0x09570, 0x052f2, 0x04970,
		0x06566, 0x0d4a0, 0x0ea50, 0x16a95, 0x05ad0, 0x02b60, 0x186e3, 0x092e0, 0x1c8d7, 0x0c950,
		0x0d4a0, 0x1d8a6, 0x0b550, 0x056a0, 0x1a5b4, 0x025d0, 0x092d0, 0x0d2b2, 0x0a950, 0x0b557,
		0x06ca0, 0x0b550, 0x15355, 0x04da0, 0x0a5b0, 0x14573, 0x052b0, 0x0a9a8, 0x0e950, 0x06aa0,
		0x0aea6, 0x0ab50, 0x04b60, 0x0aae4, 0x0a570, 0x05260, 0x0f263, 0x0d950, 0x05b57, 0x056a0,
		0x096d0, 0x04dd5, 0x04ad0, 0x0a4d0, 0x0d4d4, 0x0d250, 0x0d558, 0x0b540, 0x0b6a0, 0x195a6,
		0x095b0, 0x049b0, 0x0a974, 0x0a4b0, 0x0b27a, 0x06a50, 0x06d40, 0x0af46, 0x0ab60, 0x09570,
		0x04af5, 0x04970, 0x064b0, 0x074a3, 0x0ea50, 0x06b58, 0x05ac0, 0x0ab60, 0x096d5, 0x092e0,
		0x0c960, 0x0d954, 0x0d4a0, 0x0da50, 0x07552, 0x056a0, 0x0abb7, 0x025d0, 0x092d0, 0x0cab5,
		0x0a950, 0x0b4a0, 0x0baa4, 0x0ad50, 0x055d9, 0x04ba0, 0x0a5b0, 0x15176, 0x052b0, 0x0a930,
		0x07954, 0x06aa0, 0x0ad50, 0x05b52, 0x04b60, 0x0a6e6, 0x0a4e0, 0x0d260, 0x0ea65, 0x0d530,
		0x05aa0, 0x076a3, 0x096d0, 0x04afb, 0x04ad0, 0x0a4d0, 0x1d0b6, 0x0d250, 0x0d520, 0x0dd45,
		0x0b5a0, 0x056d0, 0x055b2, 0x049b0, 0x0a577, 0x0a4b0, 0x0aa50, 0x1b255, 0x06d20, 0x0ada0,
		0x14b63, 0x09370, 0x049f8, 0x04970, 0x064b0, 0x168a6, 0x0ea50, 0x06aa0, 0x1a6c4, 0x0aae0,
		0x092e0, 0x0d2e3, 0x0c960, 0x0d557, 0x0d4a0, 0x0da50, 0x05d55, 0x056a0, 0x0a6d0, 0x055d4,
		0x052d0, 0x0a9b8, 0x0a950, 0x0b4a0, 0x0b6a6, 0x0ad50, 0x055a0, 0x0aba4, 0x0a5b0, 0x052b0,
		0x0b273, 0x06930, 0x07337, 0x06aa0, 0x0ad50, 0x14b55, 0x04b60, 0x0a570, 0x054e4, 0x0d160,
		0x0e968, 0x0d520, 0x0daa0, 0x16aa6, 0x056d0, 0x04ae0, 0x0a9d4, 0x0a2d0, 0x0d150, 0x0f252,
		0x0d520
	];

	function pad( value, size ) {
		var text = String( value );
		while ( text.length < size ) {
			text = '0' + text;
		}
		return text;
	}

	function isoFrom( year, month, day ) {
		return pad( year, 4 ) + '-' + pad( month, 2 ) + '-' + pad( day, 2 );
	}

	function isIso( value ) {
		if ( ! /^\d{4}-\d{2}-\d{2}$/.test( value || '' ) ) {
			return false;
		}
		var parts = value.split( '-' );
		var date = new Date( Number( parts[ 0 ] ), Number( parts[ 1 ] ) - 1, Number( parts[ 2 ] ) );
		return date.getFullYear() === Number( parts[ 0 ] ) && date.getMonth() === Number( parts[ 1 ] ) - 1 && date.getDate() === Number( parts[ 2 ] );
	}

	function gregorianToJdn( year, month, day ) {
		var a = Math.floor( ( 14 - month ) / 12 );
		var y = year + 4800 - a;
		var m = month + 12 * a - 3;
		return day + Math.floor( ( 153 * m + 2 ) / 5 ) + 365 * y + Math.floor( y / 4 ) - Math.floor( y / 100 ) + Math.floor( y / 400 ) - 32045;
	}

	function jdnToGregorian( jdn ) {
		var a = jdn + 32044;
		var b = Math.floor( ( 4 * a + 3 ) / 146097 );
		var c = a - Math.floor( 146097 * b / 4 );
		var d = Math.floor( ( 4 * c + 3 ) / 1461 );
		var e = c - Math.floor( 1461 * d / 4 );
		var m = Math.floor( ( 5 * e + 2 ) / 153 );
		return {
			year: 100 * b + d - 4800 + Math.floor( m / 10 ),
			month: m + 3 - 12 * Math.floor( m / 10 ),
			day: e - Math.floor( ( 153 * m + 2 ) / 5 ) + 1
		};
	}

	function gregorianToPersian( gy, gm, gd ) {
		var gDays = [ 0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334 ];
		var jy;
		if ( gy > 1600 ) {
			jy = 979;
			gy -= 1600;
		} else {
			jy = 0;
			gy -= 621;
		}
		var gy2 = gm > 2 ? gy + 1 : gy;
		var days = 365 * gy + Math.floor( ( gy2 + 3 ) / 4 ) - Math.floor( ( gy2 + 99 ) / 100 ) + Math.floor( ( gy2 + 399 ) / 400 ) - 80 + gd + gDays[ gm - 1 ];
		jy += 33 * Math.floor( days / 12053 );
		days %= 12053;
		jy += 4 * Math.floor( days / 1461 );
		days %= 1461;
		if ( days > 365 ) {
			jy += Math.floor( ( days - 1 ) / 365 );
			days = ( days - 1 ) % 365;
		}
		var jm = days < 186 ? 1 + Math.floor( days / 31 ) : 7 + Math.floor( ( days - 186 ) / 30 );
		var jd = 1 + ( days < 186 ? days % 31 : ( days - 186 ) % 30 );
		return { year: jy, month: jm, day: jd, leap: false };
	}

	function persianToGregorian( jy, jm, jd ) {
		if ( jy < 1 || jm < 1 || jm > 12 || jd < 1 || jd > 31 ) {
			return null;
		}
		var gy;
		if ( jy > 979 ) {
			gy = 1600;
			jy -= 979;
		} else {
			gy = 621;
		}
		var days = 365 * jy + Math.floor( jy / 33 ) * 8 + Math.floor( ( jy % 33 + 3 ) / 4 ) + 78 + jd + ( jm < 7 ? ( jm - 1 ) * 31 : ( jm - 7 ) * 30 + 186 );
		gy += 400 * Math.floor( days / 146097 );
		days %= 146097;
		if ( days > 36524 ) {
			days--;
			gy += 100 * Math.floor( days / 36524 );
			days %= 36524;
			if ( days >= 365 ) {
				days++;
			}
		}
		gy += 4 * Math.floor( days / 1461 );
		days %= 1461;
		if ( days > 365 ) {
			gy += Math.floor( ( days - 1 ) / 365 );
			days = ( days - 1 ) % 365;
		}
		var gd = days + 1;
		var leap = ( gy % 4 === 0 && gy % 100 !== 0 ) || gy % 400 === 0;
		var sal = [ 0, 31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 ];
		var gm = 0;
		while ( gm < 13 && gd > sal[ gm ] ) {
			gd -= sal[ gm ];
			gm++;
		}
		if ( gm < 1 || gm > 12 || gd < 1 ) {
			return null;
		}
		return { year: gy, month: gm, day: gd };
	}

	function gregorianToHijri( gy, gm, gd ) {
		var jdn = gregorianToJdn( gy, gm, gd );
		var l = jdn - 1948440 + 10632;
		var n = Math.floor( ( l - 1 ) / 10631 );
		l = l - 10631 * n + 354;
		var j = Math.floor( ( 10985 - l ) / 5316 ) * Math.floor( 50 * l / 17719 ) + Math.floor( l / 5670 ) * Math.floor( 43 * l / 15238 );
		l = l - Math.floor( ( 30 - j ) / 15 ) * Math.floor( 17719 * j / 50 ) - Math.floor( j / 16 ) * Math.floor( 15238 * j / 43 ) + 29;
		var m = Math.floor( 24 * l / 709 );
		var d = l - Math.floor( 709 * m / 24 );
		var y = 30 * n + j - 30;
		return { year: y, month: m, day: d, leap: false };
	}

	function hijriToGregorian( hy, hm, hd ) {
		if ( hy < 1 || hm < 1 || hm > 12 || hd < 1 || hd > 30 ) {
			return null;
		}
		var jdn = Math.floor( ( 11 * hy + 3 ) / 30 ) + 354 * hy + 30 * hm - Math.floor( ( hm - 1 ) / 2 ) + hd + 1948440 - 385;
		return jdnToGregorian( jdn );
	}

	function lunarLeapMonth( year ) {
		if ( year < 1900 || year > 2100 ) {
			return 0;
		}
		return LUNAR[ year - 1900 ] & 0xf;
	}

	function lunarLeapDays( year ) {
		if ( ! lunarLeapMonth( year ) || year < 1900 || year > 2100 ) {
			return 0;
		}
		return ( LUNAR[ year - 1900 ] & 0x10000 ) ? 30 : 29;
	}

	function lunarMonthDays( year, month ) {
		if ( year < 1900 || year > 2100 || month < 1 || month > 12 ) {
			return 0;
		}
		return ( LUNAR[ year - 1900 ] & ( 0x10000 >> month ) ) ? 30 : 29;
	}

	function lunarYearDays( year ) {
		if ( year < 1900 || year > 2100 ) {
			return 0;
		}
		var info = LUNAR[ year - 1900 ];
		var sum = 348;
		for ( var bit = 0x8000; bit > 0x8; bit >>= 1 ) {
			if ( info & bit ) {
				sum++;
			}
		}
		return sum + lunarLeapDays( year );
	}

	function chineseToGregorian( year, month, day, leap ) {
		if ( year < 1900 || year > 2100 || month < 1 || month > 12 || day < 1 || day > 30 ) {
			return null;
		}
		var offset = 0;
		for ( var y = 1900; y < year; y++ ) {
			offset += lunarYearDays( y );
		}
		var leapMonth = lunarLeapMonth( year );
		if ( leap && leapMonth !== month ) {
			return null;
		}
		for ( var m = 1; m <= 12; m++ ) {
			var days = lunarMonthDays( year, m );
			if ( ! leap && month === m ) {
				if ( day > days ) {
					return null;
				}
				return jdnToGregorian( gregorianToJdn( 1900, 1, 31 ) + offset + day - 1 );
			}
			offset += days;
			if ( leapMonth === m ) {
				var leapDays = lunarLeapDays( year );
				if ( leap && month === m ) {
					if ( day > leapDays ) {
						return null;
					}
					return jdnToGregorian( gregorianToJdn( 1900, 1, 31 ) + offset + day - 1 );
				}
				offset += leapDays;
			}
		}
		return null;
	}

	function gregorianToChinese( gy, gm, gd ) {
		if ( gy < 1900 || gy > 2100 ) {
			return null;
		}
		var offset = gregorianToJdn( gy, gm, gd ) - gregorianToJdn( 1900, 1, 31 );
		if ( offset < 0 ) {
			return null;
		}
		var year = 1900;
		while ( year <= 2100 ) {
			var days = lunarYearDays( year );
			if ( offset < days ) {
				break;
			}
			offset -= days;
			year++;
		}
		if ( year > 2100 ) {
			return null;
		}
		var leapMonth = lunarLeapMonth( year );
		for ( var m = 1; m <= 12; m++ ) {
			var monthDays = lunarMonthDays( year, m );
			if ( offset < monthDays ) {
				return { year: year, month: m, day: offset + 1, leap: false };
			}
			offset -= monthDays;
			if ( leapMonth === m ) {
				var leapDays = lunarLeapDays( year );
				if ( offset < leapDays ) {
					return { year: year, month: m, day: offset + 1, leap: true };
				}
				offset -= leapDays;
			}
		}
		return null;
	}

	function toCalendar( calendar, gy, gm, gd ) {
		if ( 'persian' === calendar ) {
			return gregorianToPersian( gy, gm, gd );
		}
		if ( 'hijri' === calendar ) {
			return gregorianToHijri( gy, gm, gd );
		}
		if ( 'chinese' === calendar ) {
			return gregorianToChinese( gy, gm, gd );
		}
		return { year: gy, month: gm, day: gd, leap: false };
	}

	function toGregorian( calendar, year, month, day, leap ) {
		var result;
		if ( 'persian' === calendar ) {
			result = persianToGregorian( year, month, day );
		} else if ( 'hijri' === calendar ) {
			result = hijriToGregorian( year, month, day );
		} else if ( 'chinese' === calendar ) {
			result = chineseToGregorian( year, month, day, leap );
		} else {
			result = { year: year, month: month, day: day };
		}
		return result ? isoFrom( result.year, result.month, result.day ) : '';
	}

	function monthDays( calendar, year, month, leap ) {
		if ( 'chinese' === calendar ) {
			return leap ? ( lunarLeapMonth( year ) === month ? lunarLeapDays( year ) : 0 ) : lunarMonthDays( year, month );
		}
		if ( 'persian' === calendar ) {
			if ( month <= 6 ) {
				return 31;
			}
			if ( month <= 11 ) {
				return 30;
			}
			var test = toGregorian( 'persian', year, 12, 30, false );
			if ( test ) {
				var parts = test.split( '-' );
				var back = gregorianToPersian( Number( parts[ 0 ] ), Number( parts[ 1 ] ), Number( parts[ 2 ] ) );
				if ( back.year === year && back.month === 12 && back.day === 30 ) {
					return 30;
				}
			}
			return 29;
		}
		if ( 'hijri' === calendar ) {
			var iso = toGregorian( 'hijri', year, month, 30, false );
			if ( iso ) {
				var hp = iso.split( '-' );
				var hb = gregorianToHijri( Number( hp[ 0 ] ), Number( hp[ 1 ] ), Number( hp[ 2 ] ) );
				if ( hb.year === year && hb.month === month && hb.day === 30 ) {
					return 30;
				}
			}
			return 29;
		}
		return new Date( year, month, 0 ).getDate();
	}

	function isoToCalendar( calendar, iso ) {
		if ( ! isIso( iso ) ) {
			return null;
		}
		var parts = iso.split( '-' );
		return toCalendar( calendar, Number( parts[ 0 ] ), Number( parts[ 1 ] ), Number( parts[ 2 ] ) );
	}

	function localeFor( lang ) {
		if ( lang && 'site' !== lang && data.locales && data.locales[ lang ] ) {
			return data.locales[ lang ];
		}
		return {
			weekdays: data.weekdays || DEFAULT_WEEK,
			months: data.months || {},
			labels: data.labels || {}
		};
	}

	function digitsText( text, digits ) {
		var map = NUMERALS[ digits ];
		if ( ! map ) {
			return String( text );
		}
		return String( text ).replace( /[0-9]/g, function ( digit ) {
			return map[ digit ] || digit;
		} );
	}

	function chineseNumber( number ) {
		var digits = [ '', '一', '二', '三', '四', '五', '六', '七', '八', '九' ];
		number = Number( number );
		if ( number < 0 || number > 99 ) {
			return String( number );
		}
		if ( number < 10 ) {
			return '' === digits[ number ] ? '〇' : digits[ number ];
		}
		var tens = Math.floor( number / 10 );
		var ones = number % 10;
		return ( 1 === tens ? '' : digits[ tens ] ) + '十' + digits[ ones ];
	}

	function numberText( number, digits, kind ) {
		if ( 'chinese' === digits && 'year' !== kind ) {
			return chineseNumber( number );
		}
		return digitsText( String( number ), digits );
	}

	function monthName( calendar, month, loc ) {
		var months = ( loc && loc.months ) || {};
		var list = months[ calendar ] || months.gregorian || [];
		return list[ month - 1 ] || String( month );
	}

	function displayText( calendar, iso, opts ) {
		var parts = isoToCalendar( calendar, iso );
		if ( ! parts ) {
			return '';
		}
		if ( 'numeric' === opts.format ) {
			var numeric = pad( parts.year, 4 ) + '-' + pad( parts.month, 2 ) + ( parts.leap ? 'L' : '' ) + '-' + pad( parts.day, 2 );
			return digitsText( numeric, opts.digits );
		}
		var loc = localeFor( opts.lang );
		var labels = loc.labels || {};
		return numberText( parts.day, opts.digits, 'day' ) + ' ' + ( parts.leap ? ( labels.leap || 'Leap' ) + ' ' : '' ) + monthName( calendar, parts.month, loc ) + ' ' + numberText( parts.year, opts.digits, 'year' );
	}

	function todayIso() {
		var now = new Date();
		return isoFrom( now.getFullYear(), now.getMonth() + 1, now.getDate() );
	}

	function make( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( undefined !== text ) {
			node.textContent = text;
		}
		return node;
	}

	function bind( wrap, input, button, popup, calendar, style, opts ) {
		var state = { year: 0, month: 1, leap: false, open: false };
		opts = opts || { lang: 'site', digits: 'latin', weekStart: 0, format: 'auto' };
		var loc = localeFor( opts.lang );
		var labels = loc.labels || {};

		function updateDisplay() {
			var text = displayText( calendar, input.value, opts );
			if ( ! text ) {
				text = input.getAttribute( 'data-date-placeholder' ) || input.getAttribute( 'placeholder' ) || labels.choose || 'Choose a date';
			}
			button.textContent = text;
			button.classList.toggle( 'has-value', !! input.value );
		}

		function close() {
			if ( state.open ) {
				state.open = false;
				popup.hidden = true;
				popup.innerHTML = '';
				button.setAttribute( 'aria-expanded', 'false' );
			}
		}

		function setValue( iso ) {
			var descriptor = Object.getOwnPropertyDescriptor( HTMLInputElement.prototype, 'value' );
			if ( descriptor && descriptor.set ) {
				descriptor.set.call( input, iso );
			} else {
				input.value = iso;
			}
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			updateDisplay();
		}

		function setViewFrom( iso ) {
			var parts = isoToCalendar( calendar, iso );
			if ( ! parts ) {
				parts = isoToCalendar( calendar, todayIso() );
			}
			if ( ! parts ) {
				parts = { year: 2024, month: 1, leap: false };
			}
			state.year = parts.year;
			state.month = parts.month;
			state.leap = !! parts.leap;
		}

		function nav( step ) {
			if ( 'chinese' === calendar ) {
				if ( step > 0 ) {
					if ( state.leap ) {
						state.leap = false;
						state.month++;
					} else if ( lunarLeapMonth( state.year ) === state.month ) {
						state.leap = true;
						return;
					} else {
						state.month++;
					}
				} else if ( state.leap ) {
					state.leap = false;
					return;
				} else if ( state.month > 1 && lunarLeapMonth( state.year ) === state.month - 1 ) {
					state.month--;
					state.leap = true;
					return;
				} else {
					state.month--;
				}
				if ( state.month < 1 ) {
					state.month = 12;
					state.year--;
				} else if ( state.month > 12 ) {
					state.month = 1;
					state.year++;
				}
				if ( state.year < 1900 ) {
					state.year = 1900;
					state.month = 1;
					state.leap = false;
				} else if ( state.year > 2100 ) {
					state.year = 2100;
					state.month = 12;
					state.leap = false;
				} else if ( state.leap && lunarLeapMonth( state.year ) !== state.month ) {
					state.leap = false;
				}
				return;
			}
			state.month += step;
			if ( state.month < 1 ) {
				state.month = 12;
				state.year--;
			} else if ( state.month > 12 ) {
				state.month = 1;
				state.year++;
			}
		}

		function render() {
			popup.innerHTML = '';
			var head = make( 'div', 'checkflow-date__head' );
			var prev = make( 'button', 'checkflow-date__nav', '‹' );
			prev.type = 'button';
			prev.setAttribute( 'aria-label', labels.prev || 'Previous month' );
			prev.addEventListener( 'click', function ( event ) {
				event.stopPropagation();
				nav( -1 );
				render();
			} );
			var title = make( 'span', 'checkflow-date__title', ( state.leap ? ( labels.leap || 'Leap' ) + ' ' : '' ) + monthName( calendar, state.month, loc ) + ' ' + numberText( state.year, opts.digits, 'year' ) );
			var next = make( 'button', 'checkflow-date__nav', '›' );
			next.type = 'button';
			next.setAttribute( 'aria-label', labels.next || 'Next month' );
			next.addEventListener( 'click', function ( event ) {
				event.stopPropagation();
				nav( 1 );
				render();
			} );
			head.appendChild( prev );
			head.appendChild( title );
			if ( 'chinese' === calendar && lunarLeapMonth( state.year ) === state.month ) {
				var leap = make( 'button', 'checkflow-date__leap', digitsText( labels.leap || 'Leap', opts.digits ) );
				leap.type = 'button';
				leap.setAttribute( 'aria-pressed', state.leap ? 'true' : 'false' );
				leap.addEventListener( 'click', function ( event ) {
					event.stopPropagation();
					state.leap = ! state.leap;
					render();
				} );
				head.appendChild( leap );
			}
			head.appendChild( next );
			popup.appendChild( head );

			var week = make( 'div', 'checkflow-date__week' );
			var weekdays = loc.weekdays || DEFAULT_WEEK;
			for ( var w = 0; w < 7; w++ ) {
				week.appendChild( make( 'span', '', weekdays[ ( opts.weekStart + w ) % 7 ] || '' ) );
			}
			popup.appendChild( week );

			var grid = make( 'div', 'checkflow-date__grid' );
			var firstIso = toGregorian( calendar, state.year, state.month, 1, state.leap );
			var firstDate = null;
			if ( firstIso ) {
				var fp = firstIso.split( '-' );
				firstDate = new Date( Number( fp[ 0 ] ), Number( fp[ 1 ] ) - 1, Number( fp[ 2 ] ) );
			}
			var lead = firstDate ? ( firstDate.getDay() - opts.weekStart + 7 ) % 7 : 0;
			for ( var b = 0; b < lead; b++ ) {
				grid.appendChild( make( 'span', 'checkflow-date__blank' ) );
			}
			var selected = isoToCalendar( calendar, input.value );
			var today = todayIso();
			var total = monthDays( calendar, state.year, state.month, state.leap );
			for ( var day = 1; day <= total; day++ ) {
				( function ( dayNumber ) {
					var iso = toGregorian( calendar, state.year, state.month, dayNumber, state.leap );
					var cell = make( 'button', 'checkflow-date__day', numberText( dayNumber, opts.digits, 'day' ) );
					cell.type = 'button';
					if ( iso === today ) {
						cell.classList.add( 'is-today' );
					}
					if ( selected && iso && selected.year === state.year && selected.month === state.month && selected.day === dayNumber && !! selected.leap === state.leap ) {
						cell.classList.add( 'is-selected' );
						cell.setAttribute( 'aria-current', 'date' );
					}
					cell.addEventListener( 'click', function () {
						if ( iso ) {
							setValue( iso );
						}
						close();
						button.focus();
					} );
					grid.appendChild( cell );
				} )( day );
			}
			popup.appendChild( grid );

			var foot = make( 'div', 'checkflow-date__foot' );
			var todayBtn = make( 'button', 'checkflow-date__link', digitsText( labels.today || 'Today', opts.digits ) );
			todayBtn.type = 'button';
			todayBtn.addEventListener( 'click', function () {
				setValue( todayIso() );
				close();
				button.focus();
			} );
			var clearBtn = make( 'button', 'checkflow-date__link', digitsText( labels.clear || 'Clear', opts.digits ) );
			clearBtn.type = 'button';
			clearBtn.addEventListener( 'click', function () {
				setValue( '' );
				close();
				button.focus();
			} );
			foot.appendChild( todayBtn );
			foot.appendChild( clearBtn );
			popup.appendChild( foot );
		}

		function open() {
			if ( state.open ) {
				close();
				return;
			}
			updateDisplay();
			setViewFrom( input.value );
			render();
			state.open = true;
			popup.hidden = false;
			button.setAttribute( 'aria-expanded', 'true' );
		}

		wrap.classList.add( 'checkflow-date--style-' + style );
		button.addEventListener( 'click', open );
		button.setAttribute( 'aria-expanded', 'false' );
		document.addEventListener( 'click', function ( event ) {
			if ( state.open && ! wrap.contains( event.target ) ) {
				close();
			}
		} );
		document.addEventListener( 'keydown', function ( event ) {
			if ( state.open && 'Escape' === event.key ) {
				close();
				button.focus();
			}
		} );
		input.addEventListener( 'change', updateDisplay );
		input.addEventListener( 'input', updateDisplay );
		input.addEventListener( 'focus', updateDisplay );
		updateDisplay();
	}

	function optionsFrom( node ) {
		var start = node.getAttribute( 'data-week-start' ) || 'sunday';
		return {
			lang: node.getAttribute( 'data-lang' ) || 'site',
			digits: node.getAttribute( 'data-digits' ) || 'latin',
			weekStart: undefined !== WEEK_DAYS[ start ] ? WEEK_DAYS[ start ] : 0,
			format: node.getAttribute( 'data-format' ) || 'auto'
		};
	}

	function enhanceInput( input ) {
		if ( input.getAttribute( 'data-cf-enhanced' ) ) {
			return;
		}
		var calendar = input.getAttribute( 'data-calendar' ) || 'gregorian';
		var picker = input.getAttribute( 'data-picker' ) || 'native';
		var style = input.getAttribute( 'data-style' ) || 'classic';
		var opts = optionsFrom( input );
		if ( 'native' === picker && 'gregorian' === calendar ) {
			return;
		}
		input.setAttribute( 'data-cf-enhanced', '1' );
		if ( 'native' === picker ) {
			picker = 'checkflow';
		}
		var wrap = make( 'span', 'checkflow-date checkflow-date--inline' );
		input.parentNode.insertBefore( wrap, input );
		wrap.appendChild( input );
		input.classList.add( 'checkflow-date__native' );
		var button = make( 'button', 'checkflow-date__display' );
		button.type = 'button';
		button.setAttribute( 'aria-haspopup', 'dialog' );
		var popup = make( 'span', 'checkflow-date__popup' );
		popup.hidden = true;
		wrap.appendChild( button );
		wrap.appendChild( popup );
		bind( wrap, input, button, popup, calendar, style, opts );
	}

	function initWrapper( wrap ) {
		if ( wrap.getAttribute( 'data-cf-enhanced' ) ) {
			return;
		}
		var input = wrap.querySelector( '[data-cf-date-input]' );
		var button = wrap.querySelector( '[data-cf-date-display]' );
		var popup = wrap.querySelector( '[data-cf-date-popup]' );
		if ( ! input || ! button || ! popup ) {
			return;
		}
		var calendar = wrap.getAttribute( 'data-calendar' ) || 'gregorian';
		var style = wrap.getAttribute( 'data-style' ) || 'classic';
		var opts = optionsFrom( wrap );
		wrap.setAttribute( 'data-cf-enhanced', '1' );
		bind( wrap, input, button, popup, calendar, style, opts );
	}

	function init() {
		var nodes = document.querySelectorAll( '[data-cf-date]' );
		for ( var i = 0; i < nodes.length; i++ ) {
			if ( 'INPUT' === nodes[ i ].tagName ) {
				enhanceInput( nodes[ i ] );
			} else {
				initWrapper( nodes[ i ] );
			}
		}
	}

	var scheduled = false;
	function scheduleInit() {
		if ( ! scheduled ) {
			scheduled = true;
			window.setTimeout( function () {
				scheduled = false;
				init();
			}, 50 );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
	document.addEventListener( 'checkflow:refresh', init );
	// Checkout blocks and conditional fields add date inputs after load.
	if ( window.MutationObserver && document.body ) {
		new MutationObserver( scheduleInit ).observe( document.body, { childList: true, subtree: true } );
	}
} )();
