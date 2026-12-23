<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

final class OfficePersonnelExtendedInput
{
    public static function validate(array $input): array
    {
        $limits = [
            'first_name' => 100,
            'last_name' => 150,
            'email' => 190,
            'street' => 190,
            'house_number' => 20,
            'postal_code' => 20,
            'city' => 120,
            'country' => 2,
            'job_title' => 150,
            'department' => 150,
            'employment_type' => 30,
            'employment_start' => 10,
            'weekly_hours' => 10
        ];

        $result = [];

        foreach ($limits as $field => $limit) {
            $value = $input[$field] ?? '';

            if (!is_string($value)) {
                throw new \InvalidArgumentException($field);
            }

            $value = trim($value);

            if (mb_strlen($value) > $limit) {
                throw new \InvalidArgumentException($field);
            }

            $result[$field] = $value === '' ? null : $value;
        }

        if ($result['email'] !== null) {
            if (!filter_var($result['email'], FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException('Invalid email');
            }
            $result['email'] = strtolower($result['email']);
        }

        if ($result['country'] !== null) {
            $result['country'] = strtoupper($result['country']);
            if (!preg_match('/^[A-Z]{2}$/D', $result['country'])) {
                throw new \InvalidArgumentException('Invalid country');
            }
        }

        if ($result['employment_type'] !== null &&
            !in_array($result['employment_type'], [
                'employee',
                'self_employed',
                'agency',
                'intern',
                'other'
            ], true)) {
            throw new \InvalidArgumentException('Invalid employment type');
        }

        if ($result['employment_start'] !== null) {
            $date = \DateTimeImmutable::createFromFormat(
                '!Y-m-d',
                $result['employment_start']
            );

            if (!$date ||
                $date->format('Y-m-d') !== $result['employment_start']) {
                throw new \InvalidArgumentException('Invalid start date');
            }
        }

        if ($result['weekly_hours'] !== null) {
            if (!preg_match('/^\d{1,2}(\.\d{1,2})?$/D', $result['weekly_hours'])
                || (float)$result['weekly_hours'] > 60) {
                throw new \InvalidArgumentException('Invalid weekly hours');
            }
        }

        return $result;
    }
}
