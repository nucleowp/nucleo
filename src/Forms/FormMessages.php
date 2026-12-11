<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

/** Messaggi di errore del nc/native-form: stessi testi per la validazione del server e per lo script (data-nc-messages). */
final class FormMessages
{
    /** @return array<string,string> chiave => testo nella lingua del sito */
    public static function all(): array
    {
        return [
            'required' => __('This field is required.', 'nucleo'),
            'choices' => __('Choose one or more of the options.', 'nucleo'),
            'email' => __('Enter a valid email address.', 'nucleo'),
            'url' => __('Enter a valid web address starting with http or https.', 'nucleo'),
            'tel' => __('Enter a valid phone number.', 'nucleo'),
            'choice' => __('Choose one of the options.', 'nucleo'),
            'invalid' => __('Invalid value.', 'nucleo'),
            'length' => __('The text is too long.', 'nucleo'),
            'number' => __('Enter a valid number.', 'nucleo'),
            'decimals' => __('Too many decimal places.', 'nucleo'),
            'range' => __('Enter a value within the allowed range.', 'nucleo'),
            'date' => __('Enter a valid date.', 'nucleo'),
            'dateRange' => __('Enter a date within the allowed range.', 'nucleo'),
            'passwordShort' => __('The password is too short.', 'nucleo'),
            'passwordMatch' => __('The passwords do not match.', 'nucleo'),
            'passwordWrong' => __('The current password is not correct.', 'nucleo'),
            'fileType' => __('This file type is not allowed.', 'nucleo'),
            'fileSize' => __('The file is too large.', 'nucleo'),
            'fileCount' => __('Too many files.', 'nucleo'),
            'upload' => __('The file could not be uploaded. Try again.', 'nucleo'),
        ];
    }
}
