<?php

namespace App\Services\Ai;

/**
 * Built-in recipe-to-grocery knowledge (§7.1) used when no LLM provider is
 * configured, or when the LLM fails: common Indian (including Odia) dishes
 * with their grocery ingredients, dish aliases, and a parser that turns a
 * free-form shopping list or recipe ingredient block ("2 cups basmati rice,
 * 1 tsp turmeric powder, salt to taste") into clean grocery phrases.
 */
class RecipeCatalog
{
    /** Most ingredients a single request is matched against the catalog. */
    public const MAX_INGREDIENTS = 20;

    /**
     * Canonical dish => grocery ingredients (generic names, no quantities).
     *
     * @var array<string, list<string>>
     */
    private const DISHES = [
        // North Indian curries and mains.
        'paneer butter masala' => ['paneer', 'butter', 'tomato', 'onion', 'cream', 'ginger', 'garlic', 'garam masala', 'kasuri methi'],
        'butter chicken' => ['chicken', 'butter', 'tomato', 'cream', 'ginger', 'garlic', 'garam masala', 'kasuri methi', 'curd'],
        'palak paneer' => ['spinach', 'paneer', 'onion', 'tomato', 'ginger', 'garlic', 'cream', 'cumin', 'garam masala'],
        'matar paneer' => ['paneer', 'green peas', 'onion', 'tomato', 'ginger', 'garlic', 'turmeric', 'garam masala'],
        'kadai paneer' => ['paneer', 'capsicum', 'onion', 'tomato', 'ginger', 'garlic', 'coriander seeds', 'kashmiri chilli'],
        'shahi paneer' => ['paneer', 'cream', 'cashew', 'onion', 'tomato', 'curd', 'cardamom', 'ghee'],
        'paneer tikka' => ['paneer', 'curd', 'capsicum', 'onion', 'lemon', 'tandoori masala', 'gram flour', 'mustard oil'],
        'chilli paneer' => ['paneer', 'capsicum', 'onion', 'soy sauce', 'chilli sauce', 'cornflour', 'garlic', 'spring onion'],
        'malai kofta' => ['paneer', 'potato', 'cream', 'cashew', 'tomato', 'onion', 'cornflour', 'garam masala'],
        'chicken curry' => ['chicken', 'onion', 'tomato', 'ginger', 'garlic', 'turmeric', 'red chilli powder', 'garam masala', 'oil'],
        'chicken tikka masala' => ['chicken', 'curd', 'tomato', 'onion', 'cream', 'ginger', 'garlic', 'tandoori masala', 'butter'],
        'chicken 65' => ['chicken', 'curd', 'cornflour', 'curry leaves', 'red chilli powder', 'ginger', 'garlic', 'oil'],
        'chilli chicken' => ['chicken', 'capsicum', 'onion', 'soy sauce', 'chilli sauce', 'cornflour', 'garlic', 'egg'],
        'mutton curry' => ['mutton', 'onion', 'tomato', 'curd', 'ginger', 'garlic', 'garam masala', 'mustard oil'],
        'rogan josh' => ['mutton', 'curd', 'kashmiri chilli', 'fennel', 'ginger', 'cardamom', 'ghee'],
        'keema' => ['minced meat', 'onion', 'tomato', 'green peas', 'ginger', 'garlic', 'garam masala'],
        'egg curry' => ['egg', 'onion', 'tomato', 'ginger', 'garlic', 'turmeric', 'garam masala', 'oil'],
        'fish curry' => ['fish', 'onion', 'tomato', 'mustard oil', 'turmeric', 'red chilli powder', 'ginger', 'garlic'],
        'aloo gobi' => ['potato', 'cauliflower', 'onion', 'tomato', 'turmeric', 'cumin', 'ginger', 'coriander'],
        'aloo matar' => ['potato', 'green peas', 'onion', 'tomato', 'turmeric', 'cumin', 'garam masala'],
        'dum aloo' => ['baby potato', 'curd', 'onion', 'tomato', 'kashmiri chilli', 'ginger', 'garam masala', 'oil'],
        'bhindi masala' => ['okra', 'onion', 'tomato', 'turmeric', 'amchur', 'cumin', 'oil'],
        'baingan bharta' => ['brinjal', 'onion', 'tomato', 'garlic', 'green chilli', 'coriander', 'mustard oil'],
        'rajma' => ['rajma', 'onion', 'tomato', 'ginger', 'garlic', 'cumin', 'garam masala', 'ghee'],
        'chole' => ['chickpea', 'onion', 'tomato', 'ginger', 'garlic', 'chole masala', 'tea'],
        'dal' => ['toor dal', 'onion', 'tomato', 'turmeric', 'cumin', 'ghee', 'garlic'],
        'dal tadka' => ['toor dal', 'onion', 'tomato', 'garlic', 'cumin', 'ghee', 'red chilli', 'turmeric'],
        'dal makhani' => ['urad dal', 'rajma', 'butter', 'cream', 'tomato', 'ginger', 'garlic', 'garam masala'],
        'kadhi pakora' => ['curd', 'gram flour', 'onion', 'fenugreek seeds', 'turmeric', 'curry leaves', 'oil'],
        // Rice dishes.
        'biryani' => ['basmati rice', 'onion', 'curd', 'ginger', 'garlic', 'biryani masala', 'ghee', 'mint', 'saffron'],
        'chicken biryani' => ['basmati rice', 'chicken', 'onion', 'curd', 'ginger', 'garlic', 'biryani masala', 'ghee', 'mint'],
        'veg biryani' => ['basmati rice', 'carrot', 'beans', 'green peas', 'onion', 'curd', 'biryani masala', 'ghee', 'mint'],
        'pulao' => ['basmati rice', 'green peas', 'carrot', 'onion', 'bay leaf', 'cumin', 'ghee'],
        'jeera rice' => ['basmati rice', 'cumin', 'ghee', 'bay leaf'],
        'lemon rice' => ['rice', 'lemon', 'peanut', 'mustard seeds', 'curry leaves', 'turmeric', 'urad dal'],
        'curd rice' => ['rice', 'curd', 'milk', 'mustard seeds', 'curry leaves', 'ginger', 'pomegranate'],
        'khichdi' => ['rice', 'moong dal', 'ghee', 'cumin', 'turmeric', 'ginger'],
        'fried rice' => ['rice', 'carrot', 'beans', 'capsicum', 'spring onion', 'soy sauce', 'garlic', 'egg'],
        'bisi bele bath' => ['rice', 'toor dal', 'tamarind', 'bisi bele bath masala', 'carrot', 'beans', 'ghee'],
        // Breads.
        'aloo paratha' => ['atta', 'potato', 'ghee', 'green chilli', 'coriander', 'ajwain'],
        'roti' => ['atta', 'ghee', 'salt'],
        'puri bhaji' => ['atta', 'potato', 'onion', 'oil', 'turmeric', 'mustard seeds', 'green chilli'],
        'thepla' => ['atta', 'methi leaves', 'curd', 'turmeric', 'red chilli powder', 'oil'],
        'naan' => ['maida', 'curd', 'yeast', 'butter', 'garlic', 'milk'],
        // South Indian.
        'idli' => ['idli rice', 'urad dal', 'fenugreek seeds', 'salt'],
        'dosa' => ['dosa rice', 'urad dal', 'fenugreek seeds', 'oil'],
        'masala dosa' => ['dosa rice', 'urad dal', 'potato', 'onion', 'mustard seeds', 'curry leaves', 'turmeric', 'oil'],
        'uttapam' => ['dosa batter', 'onion', 'tomato', 'green chilli', 'coriander', 'oil'],
        'medu vada' => ['urad dal', 'curry leaves', 'black pepper', 'ginger', 'oil'],
        'sambar' => ['toor dal', 'sambar powder', 'tamarind', 'drumstick', 'onion', 'tomato', 'curry leaves', 'mustard seeds'],
        'rasam' => ['toor dal', 'tomato', 'tamarind', 'rasam powder', 'black pepper', 'garlic', 'curry leaves'],
        'upma' => ['sooji', 'onion', 'mustard seeds', 'curry leaves', 'green chilli', 'urad dal', 'ghee'],
        'pongal' => ['rice', 'moong dal', 'black pepper', 'cumin', 'ghee', 'cashew', 'ginger'],
        'avial' => ['coconut', 'drumstick', 'carrot', 'beans', 'raw banana', 'curd', 'coconut oil', 'curry leaves'],
        'coconut chutney' => ['coconut', 'roasted chana dal', 'green chilli', 'mustard seeds', 'curry leaves'],
        // Breakfast and snacks.
        'poha' => ['poha', 'onion', 'peanut', 'potato', 'turmeric', 'curry leaves', 'lemon'],
        'sabudana khichdi' => ['sabudana', 'peanut', 'potato', 'green chilli', 'cumin', 'ghee', 'lemon'],
        'omelette' => ['egg', 'onion', 'tomato', 'green chilli', 'butter', 'salt'],
        'egg bhurji' => ['egg', 'onion', 'tomato', 'green chilli', 'turmeric', 'butter', 'coriander'],
        'sandwich' => ['bread', 'butter', 'cheese', 'tomato', 'cucumber', 'potato'],
        'pav bhaji' => ['pav', 'potato', 'cauliflower', 'green peas', 'capsicum', 'tomato', 'onion', 'pav bhaji masala', 'butter'],
        'vada pav' => ['pav', 'potato', 'gram flour', 'garlic', 'green chilli', 'mustard seeds', 'oil'],
        'misal pav' => ['moth beans', 'pav', 'onion', 'tomato', 'farsan', 'misal masala', 'lemon'],
        'dhokla' => ['gram flour', 'curd', 'eno', 'mustard seeds', 'curry leaves', 'green chilli', 'sugar'],
        'samosa' => ['maida', 'potato', 'green peas', 'cumin', 'garam masala', 'oil'],
        'pakora' => ['gram flour', 'onion', 'potato', 'green chilli', 'ajwain', 'oil'],
        'pani puri' => ['puri', 'potato', 'chickpea', 'tamarind', 'mint', 'chaat masala'],
        'bhel puri' => ['puffed rice', 'sev', 'onion', 'tomato', 'tamarind chutney', 'peanut', 'coriander'],
        'momos' => ['maida', 'cabbage', 'carrot', 'onion', 'garlic', 'soy sauce'],
        'hakka noodles' => ['noodles', 'cabbage', 'carrot', 'capsicum', 'spring onion', 'soy sauce', 'vinegar', 'garlic'],
        'manchurian' => ['cabbage', 'carrot', 'cornflour', 'maida', 'soy sauce', 'garlic', 'spring onion'],
        'maggi' => ['noodles', 'onion', 'tomato', 'peas'],
        'pasta' => ['pasta', 'tomato', 'garlic', 'cheese', 'olive oil', 'oregano'],
        'pancake' => ['flour', 'milk', 'egg', 'sugar', 'butter', 'honey'],
        'salad' => ['cucumber', 'tomato', 'onion', 'lettuce', 'lemon'],
        'raita' => ['curd', 'cucumber', 'onion', 'cumin', 'mint'],
        // Drinks.
        'tea' => ['tea', 'milk', 'sugar', 'ginger'],
        'chai' => ['tea', 'milk', 'sugar', 'ginger', 'cardamom'],
        'coffee' => ['coffee', 'milk', 'sugar'],
        'lassi' => ['curd', 'sugar', 'cardamom', 'milk'],
        // Sweets.
        'kheer' => ['rice', 'milk', 'sugar', 'cardamom', 'cashew', 'almond', 'raisins'],
        'gajar halwa' => ['carrot', 'milk', 'sugar', 'ghee', 'cardamom', 'cashew', 'khoya'],
        'suji halwa' => ['sooji', 'ghee', 'sugar', 'cardamom', 'cashew', 'raisins'],
        'gulab jamun' => ['khoya', 'maida', 'sugar', 'cardamom', 'ghee', 'rose water'],
        'besan ladoo' => ['gram flour', 'ghee', 'sugar', 'cardamom', 'cashew'],
        // Odia.
        'dalma' => ['toor dal', 'pumpkin', 'raw banana', 'brinjal', 'potato', 'panch phoron', 'ghee', 'coconut', 'cumin'],
        'pakhala' => ['rice', 'curd', 'cumin', 'curry leaves', 'green chilli', 'lemon', 'onion'],
        'santula' => ['papaya', 'potato', 'brinjal', 'pumpkin', 'milk', 'panch phoron', 'green chilli', 'ghee'],
        'chhena poda' => ['paneer', 'sugar', 'sooji', 'cardamom', 'ghee', 'cashew', 'raisins'],
        'chhena jhili' => ['paneer', 'maida', 'sugar', 'ghee', 'cardamom'],
        'rasabali' => ['paneer', 'milk', 'sugar', 'cardamom', 'ghee', 'maida'],
        'rasagola' => ['milk', 'lemon', 'sugar', 'cardamom'],
        'machha besara' => ['fish', 'mustard seeds', 'mustard oil', 'garlic', 'turmeric', 'green chilli', 'tomato'],
        'machha jhola' => ['fish', 'potato', 'tomato', 'mustard oil', 'turmeric', 'cumin', 'ginger', 'garlic'],
        'chingudi malai curry' => ['prawns', 'coconut milk', 'onion', 'ginger', 'garlic', 'turmeric', 'garam masala', 'mustard oil'],
        'mansa tarkari' => ['mutton', 'potato', 'onion', 'curd', 'ginger', 'garlic', 'garam masala', 'mustard oil'],
        'aloo potala rasa' => ['pointed gourd', 'potato', 'tomato', 'onion', 'ginger', 'cumin', 'garam masala', 'mustard oil'],
        'dahi baigana' => ['brinjal', 'curd', 'mustard seeds', 'curry leaves', 'green chilli', 'turmeric', 'mustard oil'],
        'ghanta tarkari' => ['mixed vegetables', 'raw banana', 'pumpkin', 'yellow peas', 'coconut', 'panch phoron', 'ghee'],
        'saga bhaja' => ['spinach', 'garlic', 'dry red chilli', 'mustard oil'],
        'chakuli pitha' => ['rice', 'urad dal', 'salt', 'ghee'],
        'arisa pitha' => ['rice flour', 'jaggery', 'sesame seeds', 'ghee'],
        'manda pitha' => ['rice flour', 'coconut', 'jaggery', 'cardamom', 'ghee'],
        'enduri pitha' => ['rice', 'urad dal', 'coconut', 'jaggery', 'turmeric leaves', 'black pepper'],
        'kanika' => ['basmati rice', 'ghee', 'sugar', 'cashew', 'raisins', 'cinnamon', 'cardamom', 'bay leaf'],
        'khiri' => ['rice', 'milk', 'sugar', 'cardamom', 'cashew', 'bay leaf'],
        'badi chura' => ['badi', 'onion', 'garlic', 'green chilli', 'mustard oil'],
        'chuda ghasa' => ['flattened rice', 'grated coconut', 'jaggery', 'ghee', 'banana', 'milk'],
    ];

    /**
     * Alternate spellings / regional names => canonical dish.
     *
     * @var array<string, string>
     */
    private const ALIASES = [
        'paneer makhani' => 'paneer butter masala',
        'murgh makhani' => 'butter chicken',
        'saag paneer' => 'palak paneer',
        'mutter paneer' => 'matar paneer',
        'karahi paneer' => 'kadai paneer',
        'chicken masala' => 'chicken curry',
        'mutton masala' => 'mutton curry',
        'gosht' => 'mutton curry',
        'kheema' => 'keema',
        'anda curry' => 'egg curry',
        'egg masala' => 'egg curry',
        'fish masala' => 'fish curry',
        'aloo mutter' => 'aloo matar',
        'bhindi fry' => 'bhindi masala',
        'bharta' => 'baingan bharta',
        'rajma chawal' => 'rajma',
        'chana masala' => 'chole',
        'chole bhature' => 'chole',
        'daal' => 'dal',
        'dal fry' => 'dal tadka',
        'kadhi' => 'kadhi pakora',
        'biriyani' => 'biryani',
        'biriani' => 'biryani',
        'veg pulao' => 'pulao',
        'pulav' => 'pulao',
        'khichuri' => 'khichdi',
        'khechudi' => 'khichdi',
        'khichri' => 'khichdi',
        'chapati' => 'roti',
        'chapatti' => 'roti',
        'phulka' => 'roti',
        'poori' => 'puri bhaji',
        'puri sabzi' => 'puri bhaji',
        'idly' => 'idli',
        'dosai' => 'dosa',
        'uthappam' => 'uttapam',
        'vada' => 'medu vada',
        'sambhar' => 'sambar',
        'rava upma' => 'upma',
        'ven pongal' => 'pongal',
        'aviyal' => 'avial',
        'aloo poha' => 'poha',
        'omlet' => 'omelette',
        'omelet' => 'omelette',
        'anda bhurji' => 'egg bhurji',
        'scrambled egg' => 'egg bhurji',
        'golgappa' => 'pani puri',
        'puchka' => 'pani puri',
        'gupchup' => 'pani puri',
        'bhelpuri' => 'bhel puri',
        'momo' => 'momos',
        'chowmein' => 'hakka noodles',
        'chow mein' => 'hakka noodles',
        'gobi manchurian' => 'manchurian',
        'veg manchurian' => 'manchurian',
        'pakoda' => 'pakora',
        'bhajji' => 'pakora',
        'masala chai' => 'chai',
        'cold coffee' => 'coffee',
        'payasam' => 'kheer',
        'gajar ka halwa' => 'gajar halwa',
        'sooji halwa' => 'suji halwa',
        'sheera' => 'suji halwa',
        'besan laddu' => 'besan ladoo',
        'dalama' => 'dalma',
        'pakhala bhata' => 'pakhala',
        'chenna poda' => 'chhena poda',
        'chhena podo' => 'chhena poda',
        'chenapoda' => 'chhena poda',
        'chenna jhili' => 'chhena jhili',
        'rasgulla' => 'rasagola',
        'rosogolla' => 'rasagola',
        'rasagolla' => 'rasagola',
        'macha besara' => 'machha besara',
        'fish besara' => 'machha besara',
        'macha jhola' => 'machha jhola',
        'machher jhol' => 'machha jhola',
        'prawn malai curry' => 'chingudi malai curry',
        'chingudi tarkari' => 'chingudi malai curry',
        'mutton kasa' => 'mansa tarkari',
        'mangsa tarkari' => 'mansa tarkari',
        'alu potala rasa' => 'aloo potala rasa',
        'potala rasa' => 'aloo potala rasa',
        'dahi baingan' => 'dahi baigana',
        'ghanta' => 'ghanta tarkari',
        'chakuli' => 'chakuli pitha',
        'arsa pitha' => 'arisa pitha',
        'manda' => 'manda pitha',
        'enduri' => 'enduri pitha',
        'kanika bhata' => 'kanika',
        'chuda santula' => 'chuda ghasa',
    ];

    /** Words that are never ingredients on their own. */
    private const FILLER_WORDS = [
        'a', 'an', 'the', 'of', 'some', 'few', 'little', 'bit', 'more', 'extra', 'about', 'approx', 'approximately', 'around',
        'fresh', 'freshly', 'chopped', 'finely', 'roughly', 'sliced', 'diced', 'minced', 'grated', 'crushed', 'boiled',
        'peeled', 'washed', 'soaked', 'cubed', 'mashed', 'whole', 'medium', 'large', 'small', 'big', 'ripe', 'optional',
        'kg', 'kgs', 'g', 'gm', 'gms', 'gram', 'grams', 'mg', 'ml', 'l', 'ltr', 'ltrs', 'litre', 'litres', 'liter', 'liters',
        'cup', 'cups', 'tbsp', 'tbs', 'tsp', 'tablespoon', 'tablespoons', 'teaspoon', 'teaspoons', 'pinch', 'handful',
        'piece', 'pieces', 'pc', 'pcs', 'nos', 'no', 'packet', 'packets', 'pack', 'packs', 'dozen', 'bunch', 'bunches',
        'inch', 'inches', 'sprig', 'sprigs', 'stick', 'sticks', 'can', 'cans', 'tin', 'bottle', 'bottles', 'bag', 'bags',
        'x', 'pkt', 'pkts', 'lb', 'lbs', 'oz', 'half', 'quarter',
        'i', 'me', 'my', 'we', 'need', 'want', 'buy', 'get', 'add', 'order', 'please', 'also', 'for', 'to', 'and', 'or',
        'ingredient', 'ingredients', 'recipe', 'items', 'item', 'stuff', 'things', 'list', 'shopping', 'grocery', 'groceries',
    ];

    /** Trailing qualifiers stripped from a phrase ("salt to taste"). */
    private const TRAILING_QUALIFIERS = '/\b(to taste|as required|as needed|as per taste|if needed|if required|for garnish(ing)?|for frying|for tempering|or more|or less)\b.*$/u';

    /** Request phrasing before the actual list ("ingredients for", "i need"). */
    private const LEAD_IN = '/^.*?\b(ingredients?|recipe|shopping list|grocery list|groceries|cook|make|prepare|need|buy|get me|order|add)\b\s*(for|of|to make|to cook)?\s*[:\-]?\s*/iu';

    /**
     * Number of dishes the catalog knows.
     */
    public static function count(): int
    {
        return count(self::DISHES);
    }

    /**
     * @return list<string>|null
     */
    public static function ingredientsFor(string $dish): ?array
    {
        $dish = self::ALIASES[$dish] ?? $dish;

        return self::DISHES[$dish] ?? null;
    }

    /**
     * Find the dish a message names: exact (word-boundary) alias/dish match
     * first, longest name winning ("chicken biryani" over "biryani"), then a
     * typo-tolerant pass ("biriyani", "panner butter masala").
     *
     * @return array{dish: string, ingredients: list<string>}|null
     */
    public static function match(string $message): ?array
    {
        $text = SmartSearch::normalize($message);
        if ($text === '') {
            return null;
        }

        $names = self::names();

        foreach ($names as $name) {
            if (preg_match('/\b'.preg_quote($name, '/').'\b/u', $text) === 1) {
                return self::resolve($name);
            }
        }

        $messageTokens = explode(' ', $text);
        foreach ($names as $name) {
            $nameTokens = explode(' ', $name);
            $allMatch = true;
            foreach ($nameTokens as $nameToken) {
                if (! self::fuzzyContains($messageTokens, $nameToken)) {
                    $allMatch = false;
                    break;
                }
            }
            if ($allMatch) {
                return self::resolve($name);
            }
        }

        return null;
    }

    /**
     * Turn a free-form shopping list / recipe ingredient block into clean
     * grocery phrases: quantities, units, preparation words and trailing
     * qualifiers are dropped, duplicates removed.
     *
     * @return list<string>
     */
    public static function parseIngredients(string $message): array
    {
        $body = $message;

        // "Recipe: a, b, c" / "shopping list - a, b" keep what follows the label.
        if (preg_match('/^[^,\n]{0,60}?[:]\s*(.+)$/su', $body, $m) === 1) {
            $body = $m[1];
        } else {
            $body = preg_replace(self::LEAD_IN, '', $body, 1) ?? $body;
        }

        $parts = preg_split('/[,;\n\r•|]+|\s[\-*+&]\s|\band\b|\bplus\b|\bwith\b/iu', $body) ?: [];

        $out = [];
        foreach ($parts as $part) {
            $clean = self::cleanPhrase((string) $part);
            if ($clean !== '' && ! in_array($clean, $out, true)) {
                $out[] = $clean;
            }
            if (count($out) >= self::MAX_INGREDIENTS) {
                break;
            }
        }

        return $out;
    }

    /**
     * One ingredient phrase without quantities, units or preparation words.
     */
    public static function cleanPhrase(string $phrase): string
    {
        $phrase = mb_strtolower($phrase);
        $phrase = preg_replace('/\([^)]*\)/u', ' ', $phrase) ?? $phrase;
        $phrase = preg_replace(self::TRAILING_QUALIFIERS, '', $phrase) ?? $phrase;
        // Quantities: 2, 1.5, 1/2, ½, 500g, 2kg, 3x.
        $phrase = preg_replace('/[\d]+([.,\/][\d]+)?\s*(kg|kgs|g|gm|gms|ml|l|ltr|x|pcs|pc)?\b/u', ' ', $phrase) ?? $phrase;
        $phrase = preg_replace('/[¼½¾⅓⅔⅛]/u', ' ', $phrase) ?? $phrase;
        $phrase = preg_replace('/[^\p{L}\s]+/u', ' ', $phrase) ?? $phrase;

        $words = array_values(array_filter(
            explode(' ', preg_replace('/\s+/u', ' ', $phrase) ?? ''),
            fn ($w) => $w !== '' && ! in_array($w, self::FILLER_WORDS, true),
        ));

        // "4 cloves garlic" -> garlic, but a lone "cloves" is the spice.
        if (count($words) > 1) {
            $words = array_values(array_filter($words, fn ($w) => ! in_array($w, ['clove', 'cloves'], true)));
        }

        $clean = trim(implode(' ', $words));

        if ($clean === '' || mb_strlen($clean) > 40 || count($words) > 5) {
            return '';
        }

        return $clean;
    }

    /**
     * Every dish name and alias, longest first.
     *
     * @return list<string>
     */
    private static function names(): array
    {
        $names = array_merge(array_keys(self::DISHES), array_keys(self::ALIASES));
        usort($names, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        return $names;
    }

    /**
     * @return array{dish: string, ingredients: list<string>}
     */
    private static function resolve(string $name): array
    {
        $dish = self::ALIASES[$name] ?? $name;

        return ['dish' => $dish, 'ingredients' => self::DISHES[$dish]];
    }

    /**
     * @param  list<string>  $tokens
     */
    private static function fuzzyContains(array $tokens, string $needle): bool
    {
        $len = mb_strlen($needle);

        foreach ($tokens as $token) {
            if ($token === $needle) {
                return true;
            }
            // Short names ("pasta" vs "paste") are too close to other words.
            if ($len >= 6 && mb_strlen($token) >= 5 && levenshtein($token, $needle) <= ($len >= 9 ? 2 : 1)) {
                return true;
            }
        }

        return false;
    }
}
