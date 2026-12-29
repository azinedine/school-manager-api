<?php

namespace App\Enums;

use App\Models\Level;

enum EducationLevel: string
{
    case MIDDLE = 'middle';
    case SECONDARY = 'secondary';

    public function code(): string
    {
        return match ($this) {
            self::MIDDLE => 'CEM',
            self::SECONDARY => 'LYCEE',
        };
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::MIDDLE => 'التعليم المتوسط (CEM)',
            self::SECONDARY => 'التعليم الثانوي (Lycée)',
        };
    }

    public function labelFr(): string
    {
        return match ($this) {
            self::MIDDLE => 'Enseignement Moyen (CEM)',
            self::SECONDARY => 'Enseignement Secondaire (Lycée)',
        };
    }

    public function labelEn(): string
    {
        return match ($this) {
            self::MIDDLE => 'Middle School (CEM)',
            self::SECONDARY => 'Secondary School (Lycée)',
        };
    }

    /**
     * @return list<string>
     */
    public function allowedGrades(): array
    {
        return match ($this) {
            self::MIDDLE => ['1AM', '2AM', '3AM', '4AM'],
            self::SECONDARY => ['1AS', '2AS', '3AS'],
        };
    }

    /**
     * @return list<array{code: string, label_ar: string, label_fr: string, label_en: string}>
     */
    public function gradeOptions(): array
    {
        return match ($this) {
            self::MIDDLE => [
                ['code' => '1AM', 'label_ar' => 'السنة الأولى متوسط (1AM)', 'label_fr' => '1ère Année Moyenne (1AM)', 'label_en' => '1st Year Middle (1AM)'],
                ['code' => '2AM', 'label_ar' => 'السنة الثانية متوسط (2AM)', 'label_fr' => '2ème Année Moyenne (2AM)', 'label_en' => '2nd Year Middle (2AM)'],
                ['code' => '3AM', 'label_ar' => 'السنة الثالثة متوسط (3AM)', 'label_fr' => '3ème Année Moyenne (3AM)', 'label_en' => '3rd Year Middle (3AM)'],
                ['code' => '4AM', 'label_ar' => 'السنة الرابعة متوسط (4AM)', 'label_fr' => '4ème Année Moyenne (4AM)', 'label_en' => '4th Year Middle (4AM)'],
            ],
            self::SECONDARY => [
                ['code' => '1AS', 'label_ar' => 'السنة الأولى ثانوي (1AS)', 'label_fr' => '1ère Année Secondaire (1AS)', 'label_en' => '1st Year Secondary (1AS)'],
                ['code' => '2AS', 'label_ar' => 'السنة الثانية ثانوي (2AS)', 'label_fr' => '2ème Année Secondaire (2AS)', 'label_en' => '2nd Year Secondary (2AS)'],
                ['code' => '3AS', 'label_ar' => 'السنة الثالثة ثانوي (3AS)', 'label_fr' => '3ème Année Secondaire (3AS)', 'label_en' => '3rd Year Secondary (3AS)'],
            ],
        };
    }

    public function isGradeAllowed(string $gradeOrLevelId): bool
    {
        $normalized = strtoupper(trim($gradeOrLevelId));
        if (in_array($normalized, $this->allowedGrades(), true)) {
            return true;
        }

        if (ctype_digit(trim($gradeOrLevelId))) {
            $level = Level::find((int) $gradeOrLevelId);
            if ($level && in_array(strtoupper(trim($level->name)), $this->allowedGrades(), true)) {
                return true;
            }
        }

        return false;
    }
}
