<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Recommendations;

use Normalizer;

/** Preserve the observed store wording while grouping conservative spelling variants for ranking. */
class Vocabulary
{
    private const TECHNICAL = ['2fa', '3d', '4k', '5g', '8k', 'ac', 'ai', 'ar', 'ax', 'dc', 'ev', 'hd',
        'hz', 'io', 'ip', 'ir', 'm2', 'mm', 'pc', 'pd', 'qc', 'rf', 'sd', 'tv', 'uhd', 'ui', 'uv', 'vr', 'xl'];
    private const SPELLINGS = [
        'wifi' => 'wi-fi', 'wi fi' => 'wi-fi', 'usb c' => 'usb-c', 'usbc' => 'usb-c',
        'type c' => 'type-c', 'typec' => 'type-c',
    ];
    private const ENGLISH_DESCRIPTORS = ['big', 'fit', 'large', 'little', 'long', 'medium', 'regular', 'short', 'small'];
    private const ENGLISH_SPELLINGS = [
        'colour' => 'color', 'colours' => 'colors', 'grey' => 'gray', 'fibre' => 'fiber',
        'odour' => 'odor', 'mould' => 'mold', 'aluminium' => 'aluminum',
        'centre' => 'center', 'tyre' => 'tire', 'travelling' => 'traveling',
    ];
    private const STOP = [
        'en' => 'about after again all also and any are because been before being both but can check could did do does '
            . 'doing done each eight even ever every feel feeling feels fine first five four for from get getting give good got great had has have having '
            . 'here how just like love made make many much need new nice nine now one only other our out over please really '
            . 'said same see seven should since six some still such ten than thank thanks that the their them then there these they '
            . 'loved liking thing things this three through time those too two under until upon use used using very want was way well were what '
            . 'when where which while who why will with would you your absolutely awesome amazing anything best bought buy '
            . 'definitely exactly excellent happy helpful hello item okay perfect pretty product purchase recommend '
            . 'review reviews runs seems shopping something store super works worked working yes no not fits fitting',
        'de' => 'aber alle als also am an auch auf aus bei bin bis das dem den der des die ein eine einem einen einer '
            . 'es für ganz gut gute guten hallo hat haben hier ich im in ist ja kann kein können leider man mehr mein '
            . 'mit nicht noch nun nur oder sehr sich sie sind so toll über um und uns vom von vor war waren was weil '
            . 'wenn werden wie wieder wir wird zu zum zur danke kaufen produkt artikel funktioniert empfehle',
        'es' => 'ahora algo alguna algunos antes aquí bien bueno buena cada casi como con cómo creo cuál cuando cuanto '
            . 'del desde donde ella ellos ese eso esta está este esto fue gracias hace hasta hay hola las los más '
            . 'mejor mismo mucho muy nada nosotros para pero poco porque por puede qué que quien se según siempre '
            . 'sin sobre son solo sus también tan tengo tiene todo una uno usted producto compra funciona excelente',
        'fr' => 'alors après assez aussi autant autre avec avoir avant bien bon bonne bonjour ça car ceci cela ces '
            . 'cet cette comme comment dans des déjà donc dont elle elles encore entre est été être fait faire faut '
            . 'ici ils jamais juste les leur lui mais merci mes même moi moins mon non notre nous ont oui par pas '
            . 'peu plus pour pourtant pourquoi quand que quel quelle qui sans ses sont sous sur très tout tous une '
            . 'vos votre vous produit acheter acheté commande fonctionne recommande',
        'it' => 'abbiamo adesso agli alla alle anche ancora avere ben bene buono ciao che chi come con cosa cui dal '
            . 'dalla dalle dei degli del della delle dentro dopo dove due essere fatto fino fra gli grazie hai hanno '
            . 'ieri meglio mia mio molto nei nel nella nelle niente noi non nostro oggi ogni ora per perché poi prima '
            . 'proprio può quale quando quanto questa queste questi questo senza sono sopra sotto stato sua sul sulla '
            . 'tanto tra tutti una uno vostro prodotto acquisto ottimo funziona',
        'nl' => 'aan achter alle als altijd andere ben bij binnen boven daar dan dat deze die dit dank doen een '
            . 'eerder eigen echt gaat geen goed goede gehad hallo heb hebben heb je het hier hoe hun iets ik jouw '
            . 'kan komt kunnen langs maar meer meeste met mij mijn naar nee niet niets nog nu ook om omdat onder '
            . 'ons onze op over pas prima samen sinds sterk steeds tegen toen toch veel voor vraag vaak vanaf vanuit '
            . 'was wat wel welk welke wie wij willen worden zou zonder zullen zijn zeer werkt product aankoop',
        'pt' => 'agora ainda além algum alguma antes aqui assim bem boa bom cada como com coisa quando contra '
            . 'cujo curtir dela dele dessa deste desde deve digo ela elas ele eles em enquanto essa esse esta está '
            . 'este eu fez foi foram grande havia isso isto já mais mas melhor mesmo meu minha muito nada nem nós '
            . 'nos num numa obrigado obrigada olá onde para pela pelo podem pois por porque pode qual que quem '
            . 'sem sempre seu sim sob sobre sua tem tempo temos toda todo uma uns produto compra funciona',
    ];

    /** Return an observed phrase's comparison key. Case and spellings are only used in ranking. */
    public function key(string $value, string $language): string
    {
        $folded = $this->fold($value);
        $folded = str_replace(['‐', '‑', '–'], '-', $folded);
        $folded = (string)preg_replace_callback(
            '/\b(?:wi fi|wifi|usb c|usbc|type c|typec)\b/u',
            static fn (array $match): string => self::SPELLINGS[$match[0]],
            $folded
        );
        if ($language === 'en') {
            $folded = (string)preg_replace_callback(
                '/\p{L}+/u',
                static fn (array $match): string => self::ENGLISH_SPELLINGS[$match[0]] ?? $match[0],
                $folded
            );
        }
        return $folded;
    }

    public function fold(string $value): string
    {
        return mb_convert_case(Normalizer::normalize($value) ?: $value, MB_CASE_FOLD, 'UTF-8');
    }

    /** @return list<array{0: string, 1: int}> UTF-8 words with byte offsets. */
    public function words(string $text): array
    {
        preg_match_all(
            '/(?:wi[ \-‐‑–]?fi|usb[ \-‐‑–]?c|type[ \-‐‑–]?c)(?![\p{L}\p{N}])'
            . '|[\p{L}\p{M}\p{N}]+(?:[\-‐‑–][\p{L}\p{M}\p{N}]+)*/iu',
            $text,
            $matches,
            PREG_OFFSET_CAPTURE
        );
        return $matches[0];
    }

    /** @return array<string, true> */
    public function stopWords(string $language): array
    {
        return array_fill_keys(explode(' ', self::STOP[$language] ?? ''), true);
    }

    public function isDescriptor(string $word, string $language): bool
    {
        return $language === 'en' && in_array($this->key($word, $language), self::ENGLISH_DESCRIPTORS, true);
    }

    public function isCandidate(string $word, string $language, array $stop): bool
    {
        $key = $this->key($word, $language);
        if (isset($stop[$key]) || !preg_match('/\p{L}/u', $key)) {
            return false;
        }
        if (in_array($key, self::TECHNICAL, true)) {
            return true;
        }

        $length = mb_strlen($key, 'UTF-8');
        return $length >= 3 && $length <= 32
            && !preg_match('/\d{3,}|^(?=[\p{L}\p{N}-]*\p{N})[\p{Lu}\p{N}-]{6,}$/u', $word);
    }
}
