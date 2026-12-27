<?php

namespace App\Enums;

enum SupportCategory: string
{
    case AppProblem = 'APP_PROBLEM';
    case Question = 'QUESTION';

    public function label(): string
    {
        return match ($this) {
            self::AppProblem => 'Kendala Aplikasi',
            self::Question => 'Saran atau Pertanyaan',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::AppProblem => 'Error, lambat, atau fitur SAM tidak jalan.',
            self::Question => 'Usulan atau pertanyaan tentang SAM.',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $category): array => [$category->value => $category->label()])->all();
    }
}
