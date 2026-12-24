<?php
/**
 * Calendar systems and date-picker metadata for date fields.
 *
 * Values are always stored as standard ISO dates (YYYY-MM-DD). Calendar
 * conversion happens only for display and for parsing a picked calendar date.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Calendar and date-picker helpers.
 */
class Checkflow_Calendar {

	/** Chinese lunar month table for 1900–2100. */
	const LUNAR_INFO = array(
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
		0x0d520,
	);

	/**
	 * Calendar choices.
	 *
	 * @return array<string,string>
	 */
	public static function calendars() {
		return array(
			'gregorian' => __( 'Gregorian', 'checkflow' ),
			'persian'   => __( 'Persian (Solar Hijri)', 'checkflow' ),
			'hijri'     => __( 'Hijri (Islamic)', 'checkflow' ),
			'chinese'   => __( 'Chinese lunar', 'checkflow' ),
		);
	}

	/**
	 * Localization choices for the calendar display and picker.
	 *
	 * @return array<string,string>
	 */
	public static function languages() {
		return array(
			'site' => __( 'Site language', 'checkflow' ),
			'en'   => __( 'English', 'checkflow' ),
			'fa'   => __( 'Persian', 'checkflow' ),
			'ar'   => __( 'Arabic', 'checkflow' ),
			'zh'   => __( 'Chinese', 'checkflow' ),
		);
	}

	/**
	 * Digit choices.
	 *
	 * @return array<string,string>
	 */
	public static function digit_sets() {
		return array(
			'latin'   => __( 'Latin (123)', 'checkflow' ),
			'persian' => __( 'Persian (۱۲۳)', 'checkflow' ),
			'arabic'  => __( 'Arabic (١٢٣)', 'checkflow' ),
			'chinese' => __( 'Chinese (一二三)', 'checkflow' ),
		);
	}

	/**
	 * First-day-of-week choices.
	 *
	 * @return array<string,string>
	 */
	public static function week_starts() {
		return array(
			'site'     => __( 'Site setting', 'checkflow' ),
			'sunday'   => __( 'Sunday', 'checkflow' ),
			'monday'   => __( 'Monday', 'checkflow' ),
			'saturday' => __( 'Saturday', 'checkflow' ),
		);
	}

	/**
	 * Date display format choices.
	 *
	 * @return array<string,string>
	 */
	public static function formats() {
		return array(
			'auto'    => __( 'Default (numbers when saved, month name in the picker)', 'checkflow' ),
			'numeric' => __( 'Numbers (2026-12-23)', 'checkflow' ),
			'text'    => __( 'Month name (23 December 2026)', 'checkflow' ),
		);
	}

	/**
	 * Sanitize a language key.
	 *
	 * @param mixed $value Raw language.
	 * @return string
	 */
	public static function sanitize_lang( $value ) {
		$value = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
		return isset( self::languages()[ $value ] ) ? $value : 'site';
	}

	/**
	 * Sanitize a digit set key.
	 *
	 * @param mixed $value Raw digit set.
	 * @return string
	 */
	public static function sanitize_digits( $value ) {
		$value = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
		return isset( self::digit_sets()[ $value ] ) ? $value : 'latin';
	}

	/**
	 * Sanitize a date display format key.
	 *
	 * @param mixed $value Raw format.
	 * @return string
	 */
	public static function sanitize_format( $value ) {
		$value = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
		return isset( self::formats()[ $value ] ) ? $value : 'auto';
	}

	/**
	 * Resolve the first day of the week to a concrete day key.
	 *
	 * "site" follows the WordPress Start of week setting.
	 *
	 * @param mixed $value Raw week start.
	 * @return string
	 */
	public static function sanitize_week_start( $value ) {
		$days = array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' );
		$value = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
		if ( '' === $value || 'site' === $value ) {
			$site = (int) get_option( 'start_of_week', 0 );
			return isset( $days[ $site ] ) ? $days[ $site ] : 'sunday';
		}
		return in_array( $value, $days, true ) ? $value : 'sunday';
	}

	/**
	 * Digit maps for the non-Latin digit sets.
	 *
	 * @param string $digits Digit set key.
	 * @return array<string,string>
	 */
	public static function numeral_map( $digits = 'latin' ) {
		$sets = array(
			'persian' => array( '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹' ),
			'arabic'  => array( '0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤', '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩' ),
			'chinese' => array( '0' => '〇', '1' => '一', '2' => '二', '3' => '三', '4' => '四', '5' => '五', '6' => '六', '7' => '七', '8' => '八', '9' => '九' ),
		);
		$digits = self::sanitize_digits( $digits );
		return isset( $sets[ $digits ] ) ? $sets[ $digits ] : array();
	}

	/**
	 * Change ASCII digits to the chosen digit set.
	 *
	 * @param string $text   Text.
	 * @param string $digits Digit set key.
	 * @return string
	 */
	public static function localize_digits( $text, $digits = 'latin' ) {
		$map = self::numeral_map( $digits );
		return $map ? strtr( (string) $text, $map ) : (string) $text;
	}

	/**
	 * Chinese numeral for a month or day number (1–99).
	 *
	 * The year stays digit by digit (二〇二六); months and days read as
	 * 十一月 and 十五 instead of 一一月 and 一五.
	 *
	 * @param int $number Number.
	 * @return string
	 */
	public static function chinese_number( $number ) {
		$number = (int) $number;
		$digits = array( '', '一', '二', '三', '四', '五', '六', '七', '八', '九' );
		if ( $number < 0 || $number > 99 ) {
			return (string) $number;
		}
		if ( $number < 10 ) {
			return '' === $digits[ $number ] ? '〇' : $digits[ $number ];
		}
		$tens = intdiv( $number, 10 );
		$ones = $number % 10;
		return ( 1 === $tens ? '' : $digits[ $tens ] ) . '十' . $digits[ $ones ];
	}

	/**
	 * Format a year, month or day number in the chosen digit style.
	 *
	 * @param int    $number Number.
	 * @param string $digits Digit set key.
	 * @param string $kind   `year` or `day` (any non-year part).
	 * @return string
	 */
	public static function localize_number( $number, $digits = 'latin', $kind = 'day' ) {
		if ( 'chinese' === self::sanitize_digits( $digits ) && 'year' !== $kind ) {
			return self::chinese_number( $number );
		}
		return self::localize_digits( (string) (int) $number, $digits );
	}

	/**
	 * Weekday, month and label names for a language.
	 *
	 * @param string $lang Language key.
	 * @return array{weekdays:array,months:array,labels:array}
	 */
	public static function names( $lang = 'site' ) {
		$lang          = self::sanitize_lang( $lang );
		$persian_latin = array( 'Farvardin', 'Ordibehesht', 'Khordad', 'Tir', 'Mordad', 'Shahrivar', 'Mehr', 'Aban', 'Azar', 'Dey', 'Bahman', 'Esfand' );
		$hijri_latin   = array( 'Muharram', 'Safar', 'Rabi I', 'Rabi II', 'Jumada I', 'Jumada II', 'Rajab', "Sha'ban", 'Ramadan', 'Shawwal', "Dhu al-Qi'dah", 'Dhu al-Hijjah' );
		if ( 'site' === $lang ) {
			$weekdays = array();
			for ( $i = 0; $i < 7; $i++ ) {
				$weekdays[] = date_i18n( 'D', gmmktime( 0, 0, 0, 1, 7 + $i, 2024 ) );
			}
			$gregorian = array();
			for ( $i = 1; $i <= 12; $i++ ) {
				$gregorian[] = date_i18n( 'F', gmmktime( 0, 0, 0, $i, 1, 2024 ) );
			}
			$chinese = array();
			for ( $i = 1; $i <= 12; $i++ ) {
				/* translators: %d: lunar month number. */
				$chinese[] = sprintf( __( 'Month %d', 'checkflow' ), $i );
			}
			return array(
				'weekdays' => $weekdays,
				'months'   => array(
					'gregorian' => $gregorian,
					'persian'   => array(
						__( 'Farvardin', 'checkflow' ),
						__( 'Ordibehesht', 'checkflow' ),
						__( 'Khordad', 'checkflow' ),
						__( 'Tir', 'checkflow' ),
						__( 'Mordad', 'checkflow' ),
						__( 'Shahrivar', 'checkflow' ),
						__( 'Mehr', 'checkflow' ),
						__( 'Aban', 'checkflow' ),
						__( 'Azar', 'checkflow' ),
						__( 'Dey', 'checkflow' ),
						__( 'Bahman', 'checkflow' ),
						__( 'Esfand', 'checkflow' ),
					),
					'hijri'     => array(
						__( 'Muharram', 'checkflow' ),
						__( 'Safar', 'checkflow' ),
						__( 'Rabi I', 'checkflow' ),
						__( 'Rabi II', 'checkflow' ),
						__( 'Jumada I', 'checkflow' ),
						__( 'Jumada II', 'checkflow' ),
						__( 'Rajab', 'checkflow' ),
						__( "Sha'ban", 'checkflow' ),
						__( 'Ramadan', 'checkflow' ),
						__( 'Shawwal', 'checkflow' ),
						__( "Dhu al-Qi'dah", 'checkflow' ),
						__( 'Dhu al-Hijjah', 'checkflow' ),
					),
					'chinese'   => $chinese,
				),
				'labels'   => array(
					'prev'   => __( 'Previous month', 'checkflow' ),
					'next'   => __( 'Next month', 'checkflow' ),
					'today'  => __( 'Today', 'checkflow' ),
					'clear'  => __( 'Clear', 'checkflow' ),
					'choose' => __( 'Choose a date', 'checkflow' ),
					'leap'   => __( 'Leap', 'checkflow' ),
				),
			);
		}

		$tables = array(
			'en' => array(
				'weekdays'  => array( 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat' ),
				'gregorian' => array( 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December' ),
				'persian'   => $persian_latin,
				'hijri'     => $hijri_latin,
				'chinese'   => 'Month %d',
				'labels'    => array( 'prev' => 'Previous month', 'next' => 'Next month', 'today' => 'Today', 'clear' => 'Clear', 'choose' => 'Choose a date', 'leap' => 'Leap' ),
			),
			'fa' => array(
				'weekdays'  => array( 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه', 'شنبه' ),
				'gregorian' => array( 'ژانویه', 'فوریه', 'مارس', 'آوریل', 'مه', 'ژوئن', 'ژوئیه', 'اوت', 'سپتامبر', 'اکتبر', 'نوامبر', 'دسامبر' ),
				'persian'   => array( 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند' ),
				'hijri'     => array( 'محرم', 'صفر', 'ربیع الاول', 'ربیع الثانی', 'جمادی الاول', 'جمادی الثانی', 'رجب', 'شعبان', 'رمضان', 'شوال', 'ذی القعده', 'ذی الحجه' ),
				'chinese'   => 'ماه %d',
				'labels'    => array( 'prev' => 'ماه قبل', 'next' => 'ماه بعد', 'today' => 'امروز', 'clear' => 'پاک کردن', 'choose' => 'یک تاریخ انتخاب کنید', 'leap' => 'کبیسه' ),
			),
			'ar' => array(
				'weekdays'  => array( 'أحد', 'إثنين', 'ثلاثاء', 'أربعاء', 'خميس', 'جمعة', 'سبت' ),
				'gregorian' => array( 'يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر' ),
				'persian'   => array( 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند' ),
				'hijri'     => array( 'محرم', 'صفر', 'ربيع الأول', 'ربيع الآخر', 'جمادى الأولى', 'جمادى الآخرة', 'رجب', 'شعبان', 'رمضان', 'شوال', 'ذو القعدة', 'ذو الحجة' ),
				'chinese'   => 'الشهر %d',
				'labels'    => array( 'prev' => 'الشهر السابق', 'next' => 'الشهر التالي', 'today' => 'اليوم', 'clear' => 'مسح', 'choose' => 'اختر تاريخًا', 'leap' => 'كبيسة' ),
			),
			'zh' => array(
				'weekdays'  => array( '周日', '周一', '周二', '周三', '周四', '周五', '周六' ),
				'gregorian' => array( '一月', '二月', '三月', '四月', '五月', '六月', '七月', '八月', '九月', '十月', '十一月', '十二月' ),
				'persian'   => $persian_latin,
				'hijri'     => $hijri_latin,
				'chinese'   => '%s月',
				'labels'    => array( 'prev' => '上个月', 'next' => '下个月', 'today' => '今天', 'clear' => '清除', 'choose' => '选择日期', 'leap' => '闰' ),
			),
		);
		$table = $tables[ $lang ];
		$months = array();
		foreach ( array( 'gregorian', 'persian', 'hijri' ) as $calendar ) {
			$months[ $calendar ] = $table[ $calendar ];
		}
		$months['chinese'] = array();
		for ( $i = 1; $i <= 12; $i++ ) {
			if ( 'zh' === $lang ) {
				$months['chinese'][] = sprintf( $table['chinese'], self::chinese_number( $i ) );
			} else {
				$months['chinese'][] = sprintf( $table['chinese'], $i );
			}
		}
		return array(
			'weekdays' => $table['weekdays'],
			'months'   => $months,
			'labels'   => $table['labels'],
		);
	}

	/**
	 * Picker libraries and their styles.
	 *
	 * @return array<string,array>
	 */
	public static function pickers() {
		$builtin = array(
			'native'    => array(
				'label'  => __( 'Browser native', 'checkflow' ),
				'styles' => array(
					'native' => __( 'Browser native', 'checkflow' ),
				),
			),
			'checkflow' => array(
				'label'  => __( 'Checkflow calendar', 'checkflow' ),
				'styles' => array(
					'classic' => __( 'Classic', 'checkflow' ),
					'compact' => __( 'Compact', 'checkflow' ),
					'dark'    => __( 'Dark', 'checkflow' ),
				),
			),
		);
		/**
		 * Filter date picker libraries and their styles.
		 *
		 * Each library has a label and a styles map of style key => label.
		 *
		 * @param array $builtin Built-in libraries.
		 */
		$pickers = apply_filters( 'checkflow_date_pickers', $builtin );
		return is_array( $pickers ) && $pickers ? $pickers : $builtin;
	}

	/**
	 * All picker styles from every library.
	 *
	 * @return array<string,string>
	 */
	public static function styles() {
		$styles = array();
		foreach ( self::pickers() as $picker ) {
			if ( ! is_array( $picker ) || empty( $picker['styles'] ) || ! is_array( $picker['styles'] ) ) {
				continue;
			}
			foreach ( $picker['styles'] as $key => $label ) {
				$key = sanitize_key( (string) $key );
				if ( '' !== $key && ! isset( $styles[ $key ] ) ) {
					$styles[ $key ] = is_scalar( $label ) ? (string) $label : $key;
				}
			}
		}
		return $styles ? $styles : array( 'classic' => __( 'Classic', 'checkflow' ) );
	}

	/**
	 * Sanitize a calendar key.
	 *
	 * @param mixed $value Raw calendar.
	 * @return string
	 */
	public static function sanitize_calendar( $value ) {
		$value = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
		return isset( self::calendars()[ $value ] ) ? $value : 'gregorian';
	}

	/**
	 * Sanitize a picker library key.
	 *
	 * @param mixed $value Raw picker.
	 * @return string
	 */
	public static function sanitize_picker( $value ) {
		$value   = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
		$pickers = self::pickers();
		return isset( $pickers[ $value ] ) ? $value : 'native';
	}

	/**
	 * Sanitize a picker style key.
	 *
	 * @param mixed $value Raw style.
	 * @return string
	 */
	public static function sanitize_style( $value ) {
		$value  = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
		$styles = self::styles();
		return isset( $styles[ $value ] ) ? $value : 'classic';
	}

	/**
	 * Resolve calendar, picker and style for a date field.
	 *
	 * A non-Gregorian calendar always uses a built-in picker because a native
	 * browser date input only offers the Gregorian calendar. The same applies
	 * when the field asks for its own language, digits or first day of week,
	 * because a native input always follows the browser locale.
	 *
	 * @param mixed $calendar   Raw calendar.
	 * @param mixed $picker     Raw picker.
	 * @param mixed $style      Raw style.
	 * @param mixed $lang       Raw language.
	 * @param mixed $digits     Raw digit set.
	 * @param mixed $week_start Raw week start.
	 * @param mixed $format     Raw date display format.
	 * @return array{calendar:string,picker:string,style:string,lang:string,digits:string,week_start:string,format:string}
	 */
	public static function resolve( $calendar, $picker = 'native', $style = 'classic', $lang = 'site', $digits = 'latin', $week_start = 'site', $format = 'auto' ) {
		$calendar   = self::sanitize_calendar( $calendar );
		$picker     = is_scalar( $picker ) ? sanitize_key( (string) $picker ) : '';
		$pickers    = self::pickers();
		$lang       = self::sanitize_lang( $lang );
		$digits     = self::sanitize_digits( $digits );
		$format     = self::sanitize_format( $format );
		$raw_week   = is_scalar( $week_start ) ? sanitize_key( (string) $week_start ) : '';
		$week_start = self::sanitize_week_start( $week_start );
		if ( ! isset( $pickers[ $picker ] ) || ! is_array( $pickers[ $picker ] ) || empty( $pickers[ $picker ]['styles'] ) || ! is_array( $pickers[ $picker ]['styles'] ) ) {
			$picker = isset( $pickers['checkflow'] ) ? 'checkflow' : (string) key( $pickers );
		}
		if ( 'native' === $picker && isset( $pickers['checkflow'] ) ) {
			$localized = 'site' !== $lang || 'latin' !== $digits || ( '' !== $raw_week && 'site' !== $raw_week && isset( self::week_starts()[ $raw_week ] ) );
			if ( 'gregorian' !== $calendar || $localized ) {
				$picker = 'checkflow';
			}
		}
		$styles = isset( $pickers[ $picker ]['styles'] ) && is_array( $pickers[ $picker ]['styles'] ) ? $pickers[ $picker ]['styles'] : array();
		$style  = is_scalar( $style ) ? sanitize_key( (string) $style ) : '';
		if ( ! isset( $styles[ $style ] ) ) {
			$style = $styles ? (string) key( $styles ) : 'classic';
		}
		return array(
			'calendar'   => $calendar,
			'picker'     => (string) $picker,
			'style'      => $style,
			'lang'       => $lang,
			'digits'     => $digits,
			'week_start' => $week_start,
			'format'     => $format,
		);
	}

	/**
	 * Resolve calendar and localization settings from a field config array.
	 *
	 * @param mixed $raw Field config array.
	 * @return array
	 */
	public static function resolve_field( $raw ) {
		$raw = is_array( $raw ) ? $raw : array();
		return self::resolve(
			isset( $raw['calendar'] ) ? $raw['calendar'] : 'gregorian',
			isset( $raw['picker'] ) ? $raw['picker'] : 'native',
			isset( $raw['style'] ) ? $raw['style'] : 'classic',
			isset( $raw['lang'] ) ? $raw['lang'] : 'site',
			isset( $raw['digits'] ) ? $raw['digits'] : 'latin',
			isset( $raw['week_start'] ) ? $raw['week_start'] : 'site',
			isset( $raw['format'] ) ? $raw['format'] : 'auto'
		);
	}

	/**
	 * Whether a value is a valid ISO date (YYYY-MM-DD).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function is_iso_date( $value ) {
		if ( ! is_scalar( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', trim( (string) $value ), $parts ) ) {
			return false;
		}
		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}

	/**
	 * Format a stored ISO date in the chosen calendar.
	 *
	 * @param string $iso      ISO date.
	 * @param mixed  $calendar Calendar key.
	 * @param array  $options  Optional lang, digits and format keys.
	 * @return string
	 */
	public static function format_iso( $iso, $calendar = 'gregorian', $options = array() ) {
		$iso = trim( (string) $iso );
		if ( ! self::is_iso_date( $iso ) ) {
			return '';
		}
		$calendar = self::sanitize_calendar( $calendar );
		$options  = is_array( $options ) ? $options : array();
		$lang     = self::sanitize_lang( isset( $options['lang'] ) ? $options['lang'] : 'site' );
		$digits   = self::sanitize_digits( isset( $options['digits'] ) ? $options['digits'] : 'latin' );
		$format   = self::sanitize_format( isset( $options['format'] ) ? $options['format'] : 'auto' );
		list( $gy, $gm, $gd ) = array_map( 'intval', explode( '-', $iso ) );
		if ( 'gregorian' === $calendar ) {
			$parts = array( 'year' => $gy, 'month' => $gm, 'day' => $gd, 'leap' => false );
		} else {
			$parts = self::gregorian_to_calendar( $calendar, $gy, $gm, $gd );
			if ( ! $parts ) {
				return '';
			}
		}
		if ( 'text' === $format ) {
			$names = self::names( $lang );
			$month = isset( $names['months'][ $calendar ][ (int) $parts['month'] - 1 ] ) ? $names['months'][ $calendar ][ (int) $parts['month'] - 1 ] : (string) (int) $parts['month'];
			$leap  = ! empty( $parts['leap'] ) ? $names['labels']['leap'] . ' ' : '';
			return self::localize_number( $parts['day'], $digits, 'day' ) . ' ' . $leap . $month . ' ' . self::localize_number( $parts['year'], $digits, 'year' );
		}
		$numeric = sprintf(
			'%04d-%02d%s-%02d',
			(int) $parts['year'],
			(int) $parts['month'],
			! empty( $parts['leap'] ) ? 'L' : '',
			(int) $parts['day']
		);
		return self::localize_digits( $numeric, $digits );
	}

	/**
	 * Convert a chosen calendar date into a stored ISO date.
	 *
	 * @param string $value    Calendar date (YYYY-MM-DD or leap YYYY-MML-DD).
	 * @param mixed  $calendar Calendar key.
	 * @return string ISO date, or empty string when invalid.
	 */
	public static function to_standard( $value, $calendar = 'gregorian' ) {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '' === $value ) {
			return '';
		}
		$calendar = self::sanitize_calendar( $calendar );
		if ( 'gregorian' === $calendar ) {
			return self::is_iso_date( $value ) ? $value : '';
		}
		if ( ! preg_match( '/^(\d{4})-(\d{1,2})(L?)-(\d{1,2})$/', $value, $parts ) ) {
			return '';
		}
		$year  = (int) $parts[1];
		$month = (int) $parts[2];
		$leap  = 'L' === $parts[3];
		$day   = (int) $parts[4];
		$g     = self::calendar_to_gregorian( $calendar, $year, $month, $day, $leap );
		if ( ! $g ) {
			return '';
		}
		return sprintf( '%04d-%02d-%02d', (int) $g['year'], (int) $g['month'], (int) $g['day'] );
	}

	/**
	 * Convert a Gregorian date into a calendar date.
	 *
	 * @param string $calendar Calendar key.
	 * @param int    $year     Gregorian year.
	 * @param int    $month    Gregorian month.
	 * @param int    $day      Gregorian day.
	 * @return array{year:int,month:int,day:int,leap:bool}|null
	 */
	public static function gregorian_to_calendar( $calendar, $year, $month, $day ) {
		$year  = (int) $year;
		$month = (int) $month;
		$day   = (int) $day;
		if ( ! checkdate( $month, $day, $year ) ) {
			return null;
		}
		switch ( self::sanitize_calendar( $calendar ) ) {
			case 'persian':
				return self::gregorian_to_persian( $year, $month, $day );
			case 'hijri':
				return self::gregorian_to_hijri( $year, $month, $day );
			case 'chinese':
				return self::gregorian_to_chinese( $year, $month, $day );
			default:
				return array( 'year' => $year, 'month' => $month, 'day' => $day, 'leap' => false );
		}
	}

	/**
	 * Convert a calendar date into a Gregorian date.
	 *
	 * @param string $calendar Calendar key.
	 * @param int    $year     Calendar year.
	 * @param int    $month    Calendar month.
	 * @param int    $day      Calendar day.
	 * @param bool   $leap     Leap month (Chinese lunar).
	 * @return array{year:int,month:int,day:int}|null
	 */
	public static function calendar_to_gregorian( $calendar, $year, $month, $day, $leap = false ) {
		$year  = (int) $year;
		$month = (int) $month;
		$day   = (int) $day;
		$leap  = (bool) $leap;
		switch ( self::sanitize_calendar( $calendar ) ) {
			case 'persian':
				return self::persian_to_gregorian( $year, $month, $day );
			case 'hijri':
				return self::hijri_to_gregorian( $year, $month, $day );
			case 'chinese':
				return self::chinese_to_gregorian( $year, $month, $day, $leap );
			default:
				return checkdate( $month, $day, $year ) ? array( 'year' => $year, 'month' => $month, 'day' => $day ) : null;
		}
	}

	/**
	 * Days in a calendar month.
	 *
	 * @param string $calendar Calendar key.
	 * @param int    $year     Calendar year.
	 * @param int    $month    Calendar month.
	 * @param bool   $leap     Leap month (Chinese lunar).
	 * @return int
	 */
	public static function month_length( $calendar, $year, $month, $leap = false ) {
		$calendar = self::sanitize_calendar( $calendar );
		if ( 'chinese' === $calendar ) {
			$year  = (int) $year;
			$month = (int) $month;
			$leap  = (bool) $leap;
			if ( $year < 1900 || $year > 2100 || $month < 1 || $month > 12 ) {
				return 0;
			}
			if ( $leap ) {
				return self::lunar_leap_month( $year ) === $month ? self::lunar_leap_days( $year ) : 0;
			}
			return self::lunar_month_days( $year, $month );
		}
		for ( $d = 31; $d >= 28; $d-- ) {
			if ( self::calendar_to_gregorian( $calendar, $year, $month, $d, false ) ) {
				return $d;
			}
		}
		return 0;
	}

	/**
	 * Gregorian date to Julian day number.
	 *
	 * @param int $year  Year.
	 * @param int $month Month.
	 * @param int $day   Day.
	 * @return int
	 */
	protected static function gregorian_to_jdn( $year, $month, $day ) {
		$a  = intdiv( 14 - (int) $month, 12 );
		$y  = (int) $year + 4800 - $a;
		$m  = (int) $month + 12 * $a - 3;
		return (int) $day + intdiv( 153 * $m + 2, 5 ) + 365 * $y + intdiv( $y, 4 ) - intdiv( $y, 100 ) + intdiv( $y, 400 ) - 32045;
	}

	/**
	 * Julian day number to Gregorian date.
	 *
	 * @param int $jdn Julian day number.
	 * @return array{year:int,month:int,day:int}
	 */
	protected static function jdn_to_gregorian( $jdn ) {
		$a     = (int) $jdn + 32044;
		$b     = intdiv( 4 * $a + 3, 146097 );
		$c     = $a - intdiv( 146097 * $b, 4 );
		$d     = intdiv( 4 * $c + 3, 1461 );
		$e     = $c - intdiv( 1461 * $d, 4 );
		$m     = intdiv( 5 * $e + 2, 153 );
		$day   = $e - intdiv( 153 * $m + 2, 5 ) + 1;
		$month = $m + 3 - 12 * intdiv( $m, 10 );
		$year  = 100 * $b + $d - 4800 + intdiv( $m, 10 );
		return array( 'year' => $year, 'month' => $month, 'day' => $day );
	}

	/**
	 * Gregorian to Persian (Jalali) raw conversion.
	 *
	 * @param int $gy Gregorian year.
	 * @param int $gm Gregorian month.
	 * @param int $gd Gregorian day.
	 * @return array{year:int,month:int,day:int,leap:bool}
	 */
	protected static function gregorian_to_persian( $gy, $gm, $gd ) {
		$g_d_m = array( 0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334 );
		if ( $gy > 1600 ) {
			$jy = 979;
			$gy -= 1600;
		} else {
			$jy = 0;
			$gy -= 621;
		}
		$gy2  = ( $gm > 2 ) ? ( $gy + 1 ) : $gy;
		$days = ( 365 * $gy ) + intdiv( $gy2 + 3, 4 ) - intdiv( $gy2 + 99, 100 ) + intdiv( $gy2 + 399, 400 ) - 80 + $gd + $g_d_m[ $gm - 1 ];
		$jy  += 33 * intdiv( $days, 12053 );
		$days %= 12053;
		$jy  += 4 * intdiv( $days, 1461 );
		$days %= 1461;
		if ( $days > 365 ) {
			$jy  += intdiv( $days - 1, 365 );
			$days = ( $days - 1 ) % 365;
		}
		$jm = ( $days < 186 ) ? 1 + intdiv( $days, 31 ) : 7 + intdiv( $days - 186, 30 );
		$jd = 1 + ( ( $days < 186 ) ? ( $days % 31 ) : ( ( $days - 186 ) % 30 ) );
		return array( 'year' => $jy, 'month' => $jm, 'day' => $jd, 'leap' => false );
	}

	/**
	 * Persian (Jalali) to Gregorian raw conversion.
	 *
	 * @param int $jy Persian year.
	 * @param int $jm Persian month.
	 * @param int $jd Persian day.
	 * @return array{year:int,month:int,day:int}|null
	 */
	protected static function persian_to_gregorian( $jy, $jm, $jd ) {
		if ( $jy < 1 || $jm < 1 || $jm > 12 || $jd < 1 || $jd > 31 ) {
			return null;
		}
		$origin = $jy;
		if ( $jy > 979 ) {
			$gy = 1600;
			$jy -= 979;
		} else {
			$gy = 621;
		}
		$days = 365 * $jy + intdiv( $jy, 33 ) * 8 + intdiv( ( $jy % 33 ) + 3, 4 ) + 78 + $jd + ( ( $jm < 7 ) ? ( $jm - 1 ) * 31 : ( ( $jm - 7 ) * 30 ) + 186 );
		$gy  += 400 * intdiv( $days, 146097 );
		$days %= 146097;
		if ( $days > 36524 ) {
			$days--;
			$gy   += 100 * intdiv( $days, 36524 );
			$days %= 36524;
			if ( $days >= 365 ) {
				$days++;
			}
		}
		$gy  += 4 * intdiv( $days, 1461 );
		$days %= 1461;
		if ( $days > 365 ) {
			$gy  += intdiv( $days - 1, 365 );
			$days = ( $days - 1 ) % 365;
		}
		$gd = $days + 1;
		$sal_a = array( 0, 31, ( ( $gy % 4 === 0 && $gy % 100 !== 0 ) || $gy % 400 === 0 ) ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 );
		$gm = 0;
		while ( $gm < 13 && $gd > $sal_a[ $gm ] ) {
			$gd -= $sal_a[ $gm ];
			$gm++;
		}
		if ( $gm < 1 || $gm > 12 || $gd < 1 || ! checkdate( $gm, $gd, $gy ) ) {
			return null;
		}
		$g    = array( 'year' => $gy, 'month' => $gm, 'day' => $gd );
		$back = self::gregorian_to_persian( $g['year'], $g['month'], $g['day'] );
		if ( (int) $back['year'] !== (int) $origin || (int) $back['month'] !== (int) $jm || (int) $back['day'] !== (int) $jd ) {
			return null;
		}
		return $g;
	}

	/**
	 * Gregorian to Hijri (civil tabular) raw conversion.
	 *
	 * @param int $gy Gregorian year.
	 * @param int $gm Gregorian month.
	 * @param int $gd Gregorian day.
	 * @return array{year:int,month:int,day:int,leap:bool}
	 */
	protected static function gregorian_to_hijri( $gy, $gm, $gd ) {
		$jdn = self::gregorian_to_jdn( $gy, $gm, $gd );
		$l   = $jdn - 1948440 + 10632;
		$n   = intdiv( $l - 1, 10631 );
		$l   = $l - 10631 * $n + 354;
		$j   = intdiv( 10985 - $l, 5316 ) * intdiv( 50 * $l, 17719 ) + intdiv( $l, 5670 ) * intdiv( 43 * $l, 15238 );
		$l   = $l - intdiv( 30 - $j, 15 ) * intdiv( 17719 * $j, 50 ) - intdiv( $j, 16 ) * intdiv( 15238 * $j, 43 ) + 29;
		$m   = intdiv( 24 * $l, 709 );
		$d   = $l - intdiv( 709 * $m, 24 );
		$y   = 30 * $n + $j - 30;
		return array( 'year' => $y, 'month' => $m, 'day' => $d, 'leap' => false );
	}

	/**
	 * Hijri (civil tabular) to Gregorian raw conversion.
	 *
	 * @param int $hy Hijri year.
	 * @param int $hm Hijri month.
	 * @param int $hd Hijri day.
	 * @return array{year:int,month:int,day:int}|null
	 */
	protected static function hijri_to_gregorian( $hy, $hm, $hd ) {
		if ( $hy < 1 || $hm < 1 || $hm > 12 || $hd < 1 || $hd > 30 ) {
			return null;
		}
		$jdn = intdiv( 11 * $hy + 3, 30 ) + 354 * $hy + 30 * $hm - intdiv( $hm - 1, 2 ) + $hd + 1948440 - 385;
		$g   = self::jdn_to_gregorian( $jdn );
		if ( ! checkdate( $g['month'], $g['day'], $g['year'] ) ) {
			return null;
		}
		$back = self::gregorian_to_hijri( $g['year'], $g['month'], $g['day'] );
		if ( (int) $back['year'] !== (int) $hy || (int) $back['month'] !== (int) $hm || (int) $back['day'] !== (int) $hd ) {
			return null;
		}
		return $g;
	}

	/**
	 * Chinese lunar year length.
	 *
	 * @param int $year Lunar year.
	 * @return int
	 */
	protected static function lunar_year_days( $year ) {
		if ( $year < 1900 || $year > 2100 ) {
			return 0;
		}
		$info = self::LUNAR_INFO[ $year - 1900 ];
		$sum  = 348;
		for ( $bit = 0x8000; $bit > 0x8; $bit >>= 1 ) {
			if ( $info & $bit ) {
				$sum++;
			}
		}
		return $sum + self::lunar_leap_days( $year );
	}

	/**
	 * Chinese lunar leap month number (0 when none).
	 *
	 * @param int $year Lunar year.
	 * @return int
	 */
	protected static function lunar_leap_month( $year ) {
		if ( $year < 1900 || $year > 2100 ) {
			return 0;
		}
		return self::LUNAR_INFO[ $year - 1900 ] & 0xf;
	}

	/**
	 * Days in the Chinese lunar leap month.
	 *
	 * @param int $year Lunar year.
	 * @return int
	 */
	protected static function lunar_leap_days( $year ) {
		if ( ! self::lunar_leap_month( $year ) ) {
			return 0;
		}
		return ( self::LUNAR_INFO[ $year - 1900 ] & 0x10000 ) ? 30 : 29;
	}

	/**
	 * Days in a Chinese lunar normal month.
	 *
	 * @param int $year  Lunar year.
	 * @param int $month Lunar month.
	 * @return int
	 */
	protected static function lunar_month_days( $year, $month ) {
		if ( $year < 1900 || $year > 2100 || $month < 1 || $month > 12 ) {
			return 0;
		}
		return ( self::LUNAR_INFO[ $year - 1900 ] & ( 0x10000 >> $month ) ) ? 30 : 29;
	}

	/**
	 * Chinese lunar to Gregorian.
	 *
	 * @param int  $ly   Lunar year.
	 * @param int  $lm   Lunar month.
	 * @param int  $ld   Lunar day.
	 * @param bool $leap Leap month flag.
	 * @return array{year:int,month:int,day:int}|null
	 */
	protected static function chinese_to_gregorian( $ly, $lm, $ld, $leap = false ) {
		$ly = (int) $ly;
		$lm = (int) $lm;
		$ld = (int) $ld;
		if ( $ly < 1900 || $ly > 2100 || $lm < 1 || $lm > 12 || $ld < 1 || $ld > 30 ) {
			return null;
		}
		$offset = 0;
		for ( $y = 1900; $y < $ly; $y++ ) {
			$offset += self::lunar_year_days( $y );
		}
		$leap_month = self::lunar_leap_month( $ly );
		if ( $leap && $leap_month !== $lm ) {
			return null;
		}
		for ( $m = 1; $m <= 12; $m++ ) {
			$days = self::lunar_month_days( $ly, $m );
			if ( ! $leap && $lm === $m ) {
				if ( $ld > $days ) {
					return null;
				}
				$offset += $ld - 1;
				return self::jdn_to_gregorian( self::gregorian_to_jdn( 1900, 1, 31 ) + $offset );
			}
			$offset += $days;
			if ( $leap_month === $m ) {
				$leap_days = self::lunar_leap_days( $ly );
				if ( $leap && $lm === $m ) {
					if ( $ld > $leap_days ) {
						return null;
					}
					$offset += $ld - 1;
					return self::jdn_to_gregorian( self::gregorian_to_jdn( 1900, 1, 31 ) + $offset );
				}
				$offset += $leap_days;
			}
		}
		return null;
	}

	/**
	 * Gregorian to Chinese lunar.
	 *
	 * @param int $gy Gregorian year.
	 * @param int $gm Gregorian month.
	 * @param int $gd Gregorian day.
	 * @return array{year:int,month:int,day:int,leap:bool}|null
	 */
	protected static function gregorian_to_chinese( $gy, $gm, $gd ) {
		if ( $gy < 1900 || $gy > 2100 ) {
			return null;
		}
		$jdn    = self::gregorian_to_jdn( $gy, $gm, $gd );
		$offset = $jdn - self::gregorian_to_jdn( 1900, 1, 31 );
		if ( $offset < 0 ) {
			return null;
		}
		$year = 1900;
		while ( $year <= 2100 ) {
			$days = self::lunar_year_days( $year );
			if ( $offset < $days ) {
				break;
			}
			$offset -= $days;
			$year++;
		}
		if ( $year > 2100 ) {
			return null;
		}
		$leap_month = self::lunar_leap_month( $year );
		for ( $m = 1; $m <= 12; $m++ ) {
			$days = self::lunar_month_days( $year, $m );
			if ( $offset < $days ) {
				return array( 'year' => $year, 'month' => $m, 'day' => $offset + 1, 'leap' => false );
			}
			$offset -= $days;
			if ( $leap_month === $m ) {
				$leap_days = self::lunar_leap_days( $year );
				if ( $offset < $leap_days ) {
					return array( 'year' => $year, 'month' => $m, 'day' => $offset + 1, 'leap' => true );
				}
				$offset -= $leap_days;
			}
		}
		return null;
	}

	/**
	 * Front-end picker configuration.
	 *
	 * @return array
	 */
	public static function js_config() {
		$site    = self::names( 'site' );
		$locales = array();
		foreach ( array_keys( self::languages() ) as $lang ) {
			if ( 'site' !== $lang ) {
				$locales[ $lang ] = self::names( $lang );
			}
		}
		$numerals = array();
		foreach ( array_keys( self::digit_sets() ) as $digits ) {
			$map = self::numeral_map( $digits );
			if ( $map ) {
				$numerals[ $digits ] = $map;
			}
		}
		return array(
			'weekdays' => $site['weekdays'],
			'months'   => $site['months'],
			'labels'   => $site['labels'],
			'locales'  => $locales,
			'numerals' => $numerals,
		);
	}
}
