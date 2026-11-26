<?php
/**
 * Absence types: IDs of new types. The ID is stored in absences and
 * allowances and never changes after creation.
 */
class AbsenceTypes {
    /**
     * ID from the name: lower case, German umlauts and ß transliterated
     * ("Ärztliche Untersuchung" -> "aerztliche_untersuchung"), every other
     * character except a-z and 0-9 becomes an underscore. Empty if the name
     * has no such letter and no digit.
     */
    public static function idFromName(string $name): string {
        $id = strtr(mb_strtolower($name, 'UTF-8'), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        return trim((string)preg_replace('/[^a-z0-9]+/', '_', $id), '_');
    }
}
