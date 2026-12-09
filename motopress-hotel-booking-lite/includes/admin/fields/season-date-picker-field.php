<?php

declare(strict_types=1);

namespace MPHB\Admin\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SeasonDatePickerField extends DatePickerField {
	const TYPE = 'season-datepicker';
}
