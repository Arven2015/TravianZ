<?php
/** English display names for the playable civilizations. */
final class BotIdentity
{
    private const NAMES = [
        1 => [
            'Gaius Lucius Marcus Quintus Titus Publius Sextus Decimus Aulus Tiberius',
            'Valerius Cornelius Fabius Julius Herennius Aemilius Flavius Cassius Claudius Aurelius',
        ],
        2 => [
            'Hilde Bruno Adalbert Gerda Eberhard Herman Adalric Bertha Gertrud Winrich',
            'Anvil Oakshield Bearclaw Aurochs Redhammer Blackpine Wolffang Falcon Longspear Stonefist',
        ],
        3 => [
            'Brennos Epona Camma Critovir Catumar Dumnorix Ategetorix Tasgetios Divico Aduatuca',
            'Hart Oakbough Mistwell Hazel Raven Birch Mistletoe Redfox Reedpipe Goldring',
        ],
        6 => [
            'Arda Uldin Bleda Rugila Ellac Dengizich Ernak Charaton Mundzuk Octar',
            'Windrider Hawk Silverrein Longbow Redmane Swiftmane Sunrider Ravensteed Eagle Starrider',
        ],
        7 => [
            'Nefre Merit Amoni Hathor Hori Nakht Sennefer Panehsy Tia Rafi',
            'Lotus Ibis Horus Goldreed Isle Dawnboat Egret Papyrus Starwheel Sundisk',
        ],
        8 => [
            'Dorion Agis Cleon Gorgo Brasidas Archidamos Clea Eurybiades Leon Androcles',
            'Bronzeshield Redcloak Pass Phalanx Ironpike Eurotas Laurel Spear Olive Rampart',
        ],
        9 => [
            'Erik Ingrid Sigurd Bjorn Freydis Harald Sven Astrid Ulf Thorstein',
            'Ravensail Frostaxe Whalesong Fjord Greywolf Northwind Keel Iceoar Windhelm Seagull',
        ],
    ];

    public static function tribes(): array
    {
        $tribes = [1, 2, 3];
        foreach ([6=>'NEW_FUNCTION_TRIBE_HUNS', 7=>'NEW_FUNCTION_TRIBE_EGIPTEANS',
                  8=>'NEW_FUNCTION_TRIBE_SPARTANS', 9=>'NEW_FUNCTION_TRIBE_VIKINGS'] as $id=>$flag) {
            if (defined($flag) && constant($flag)) $tribes[] = $id;
        }
        return $tribes;
    }

    public static function formatName(string $given, string $family, string $suffix = ''): string
    {
        $gap = USRNM_SPECIAL ? ' ' : '';
        $max = USRNM_MAX_LENGTH - strlen($suffix);
        $name = $given.$gap.$family;
        if (strlen($name) > $max) {
            // Keep the family name or epithet recognizable when a full name is too long.
            $name = $given[0].(USRNM_SPECIAL ? '. ' : '').$family;
        }
        return substr($name, 0, $max).$suffix;
    }

    public static function available(mysqli $db, string $name): bool
    {
        $p = TB_PREFIX;
        return !$db->execute_query("SELECT 1 FROM {$p}users WHERE username=? UNION ALL SELECT 1 FROM {$p}activate WHERE username=? LIMIT 1", [$name,$name])->num_rows;
    }

    public static function name(mysqli $db, int $tribe): string
    {
        [$given,$family] = self::NAMES[$tribe];
        $pairs = [];
        foreach (explode(' ', $given) as $first) {
            foreach (explode(' ', $family) as $last) $pairs[] = [$first,$last];
        }
        shuffle($pairs);
        for ($generation = 1; ; $generation++) {
            $suffix = $generation === 1 ? '' : (string)$generation;
            foreach ($pairs as [$first,$last]) {
                $name = self::formatName($first,$last,$suffix);
                if (self::available($db,$name)) return $name;
            }
        }
    }
}
