<?php

namespace App\Core;

/**
 * Form doğrulama. Kurallar: required, nullable, string, integer, numeric, email, date, boolean, array,
 * max:N, min:N, in:a,b,c, digits_between:a,b, accepted. Mesajlar Türkçedir.
 * Dönen dizi yalnızca kuralı tanımlı alanları içerir (beklenmeyen alanlar atılır).
 */
final class Validator
{
    public static function validate(array $input, array $rules, array $labels = []): array
    {
        $errors = [];
        $out = [];
        foreach ($rules as $field => $ruleStr) {
            $rules_ = is_array($ruleStr) ? $ruleStr : explode('|', $ruleStr);
            $label = $labels[$field] ?? $field;
            $v = $input[$field] ?? null;
            if (is_string($v)) $v = trim($v);
            $empty = $v === null || $v === '' || $v === [];
            if ($empty) {
                if (in_array('required', $rules_, true)) $errors[$field] = "$label alanı zorunludur.";
                elseif (in_array('accepted', $rules_, true)) $errors[$field] = "$label onaylanmalıdır.";
                elseif (in_array('boolean', $rules_, true)) $out[$field] = false;
                else $out[$field] = null;
                continue;
            }
            foreach ($rules_ as $rule) {
                [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
                $msg = match ($name) {
                    'string' => is_string($v) ? null : "$label metin olmalıdır.",
                    'integer' => filter_var($v, FILTER_VALIDATE_INT) !== false ? null : "$label tam sayı olmalıdır.",
                    'numeric' => is_numeric(str_replace(',', '.', (string) $v)) ? null : "$label sayı olmalıdır.",
                    'email' => filter_var($v, FILTER_VALIDATE_EMAIL) ? null : "$label geçerli bir e-posta olmalıdır.",
                    'date' => (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v)) ? null : "$label geçerli bir tarih olmalıdır.",
                    'array' => is_array($v) ? null : "$label liste olmalıdır.",
                    'boolean' => in_array($v, [true, false, 0, 1, '0', '1', 'on', 'true', 'false'], true) ? null : "$label evet/hayır olmalıdır.",
                    'accepted' => in_array($v, ['1', 1, 'on', 'yes', true, 'true'], true) ? null : "$label onaylanmalıdır.",
                    'max' => self::size($v, $rules_) > (float) $arg ? (self::isNumericRule($rules_) ? "$label en fazla $arg olabilir." : "$label en fazla $arg karakter olabilir.") : null,
                    'min' => self::size($v, $rules_) < (float) $arg ? "$label en az $arg olmalıdır." : null,
                    'in' => in_array((string) $v, explode(',', $arg), true) ? null : "$label geçersiz.",
                    'digits_between' => (ctype_digit((string) $v) && strlen((string) $v) >= (int) explode(',', $arg)[0] && strlen((string) $v) <= (int) explode(',', $arg)[1]) ? null : "$label $arg haneli olmalıdır.",
                    default => null,
                };
                if ($msg) { $errors[$field] = $msg; break; }
            }
            if (!isset($errors[$field])) {
                $out[$field] = in_array('boolean', $rules_, true) ? in_array($v, [true, 1, '1', 'on', 'true'], true)
                    : (in_array('integer', $rules_, true) ? (int) $v : $v);
            }
        }
        if ($errors) throw new ValidationException($errors);
        return $out;
    }

    private static function isNumericRule(array $rules): bool
    {
        return in_array('numeric', $rules, true) || in_array('integer', $rules, true);
    }

    private static function size(mixed $v, array $rules): float
    {
        if (is_array($v)) return count($v);
        if (self::isNumericRule($rules)) return (float) str_replace(',', '.', (string) $v);
        return mb_strlen((string) $v);
    }
}
