<?php

namespace App\Enums;

use Illuminate\Support\Str;

enum GrocerySection: string
{
    case Produce = 'produce';
    case Meat = 'meat';
    case Fish = 'fish';
    case Dairy = 'dairy';
    case Bakery = 'bakery';
    case Pantry = 'pantry';
    case Frozen = 'frozen';
    case Drinks = 'drinks';
    case Household = 'household';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Produce => 'Fruita i verdura',
            self::Meat => 'Carn',
            self::Fish => 'Peix',
            self::Dairy => 'Làctics i ous',
            self::Bakery => 'Pa',
            self::Pantry => 'Rebost',
            self::Frozen => 'Congelats',
            self::Drinks => 'Begudes',
            self::Household => 'Casa i higiene',
            self::Other => 'Altres',
        };
    }

    /**
     * Guess the supermarket section from a Catalan product name.
     */
    public static function guess(string $name): self
    {
        $normalized = Str::lower(Str::ascii($name));

        foreach (self::patterns() as [$section, $pattern]) {
            if (preg_match("/\\b(?:{$pattern})\\b/", $normalized) === 1) {
                return $section;
            }
        }

        return self::Other;
    }

    /**
     * Patterns in priority order: specific products go before the generic words they contain.
     *
     * @return array<int, array{self, string}>
     */
    private static function patterns(): array
    {
        return [
            [self::Frozen, 'congela\w*|gelats?|glacons?'],
            [self::Household, 'paper|detergents?|sabo|xampu|bolquers?|tovalloletes|lleixiu|suavitzant|esponj\w+|bosses|dentifric\w*|fregall\w*|rentavaixelles'],
            [self::Pantry, 'salsa|brou|farina|llauna|llaunes|conserva|fregit|pa ratllat|llet de coco|oli|vinagre|sal|sucre|pebre|especies|mel|melmelada|xocolata|cacau|galetes?|cereals?|civada|fruits secs|ametlles?|nous|avellanes?|cafe|te|infusi\w+|maionesa|mostassa|tonyina en'],
            [self::Dairy, 'llet|iogurts?|formatges?|mato|mozzarella|parmesa|mantega|nata|ous?|quefir|flams?|pasta de full|massa'],
            [self::Fish, 'peix\w*|salmo|lluc|bacalla|rap|tonyina|sardin\w+|seito\w*|gamb\w+|llagosti\w+|musclos?|calamars?|sipi\w*|pop|orada|llobarro|truita de riu|cloiss\w+|sepia'],
            [self::Meat, 'carn|pollastre|gall dindi|gall|vedella|porc|xai|conill|pernil|botifarr\w+|salsitx\w+|hamburgues\w*|llom|bacon|cansalada|xorico|fuet|mandonguill\w+|pilotes?|cuixes?|contracuix\w+|costell\w+|anec'],
            [self::Drinks, 'aigua|sucs?|cervesa|cerveses|vi|vins|cava|refresc\w*|llimonada|gasosa|begud\w+'],
            [self::Produce, 'verdur\w+|fruit\w+|tomaquets?|ceba|cebes|cebetes|alls?|patat\w+|pastanag\w+|enciams?|carbass\w+|albergini\w+|pebrots?|broquils?|cols?|coliflors?|espinacs?|bledes?|monget(?:a|es) (?:verd\w+|tendr\w+)|porros?|api|cogombres?|bolets?|xampinyons?|carxof\w+|esparrecs?|pesols?|raves?|remolatx\w+|moniatos?|alvocats?|julivert|alfabrega|gingebre|pomes?|poma|peres?|platans?|taronj\w+|mandarin\w+|llimon\w*|llimes?|maduix\w+|raim|melo|melons?|sindri\w+|pressecs?|kiwis?|pinya|mangos?|cireres?|nabius?|rucula|canonges|olives?'],
            [self::Bakery, 'pa|pans?|panets?|baguettes?|barres?|croissants?|brioix\w*|coques?|coca|torrades|pita|tortill\w+'],
            [self::Pantry, 'arros|pasta|macarrons?|espaguetis?|fideus?|galets?|lasany\w*|canelons|cuscus|quinoa|llenties|cigrons|monget(?:a|es)|llegums?|tofu'],
        ];
    }
}
