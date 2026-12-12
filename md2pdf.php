<?php
/**
 * md2pdf.php — Markdown → PDF export pipeline (MD2PDF)
 * ====================================================
 *
 * Převede VŠECHNY soubory odpovídající vzoru `glob` (z configu) na samostatná,
 * profesionálně vysázená PDF (jeden PDF na dokument, stejný basename).
 *
 * Vlastní řádkový markdown konvertor + mPDF; nabízí:
 *   - běh nad glob vzorem z configu (názvy se NEhardkódují),
 *   - titulní blok (titul z H1, autor, firma, verze + datum z úvodního blockquote),
 *   - hlavičku/patičku na každé stránce (texty z configu),
 *   - callout boxy (blockquote ⚠️) se zachováním vnitřních seznamů/nadpisů,
 *   - render mermaid diagramů přes mermaid-cli (mmdc) do PNG,
 *   - auto-zmenšení písma širokých code-bloků (ASCII diagramy) a tabulek,
 *   - kompletní náhradu emoji dle skutečného pokrytí záložního fontu DejaVu.
 *
 * Zdrojové .md jsou STRIKTNĚ READ-ONLY — nikdy se nemodifikují.
 *
 * Použití:
 *   php tools/md2pdf.php                  # převede všechny dle 'glob' z configu
 *   php tools/md2pdf.php Nazev            # převede jen jeden (basename, .md volitelné)
 *   php tools/md2pdf.php --config=jiny.php   # použij jinou konfiguraci
 *   php tools/md2pdf.php --renderer=chrome   # přebij renderer z configu (mpdf|chrome)
 *   php tools/md2pdf.php --theme=serious     # přebij barevné téma (violet|serious)
 *   php tools/md2pdf.php --suffix=-serious   # přípona názvu PDF (README-serious.pdf)
 *   php tools/md2pdf.php --print-config   # vypiš JSON {source_dir,output_dir,glob}
 *
 * Konstanty/texty specifické pro projekt (cesty, glob, identita, překlad,
 * logo) jsou v `md2pdf.config.php` vedle skriptu — pro jiný projekt se
 * upravuje JEN ten soubor.
 *
 * Exit kód: 0 = vše OK, 1 = chyba.
 */

declare(strict_types=1);
mb_internal_encoding('UTF-8');

require __DIR__ . '/vendor/autoload.php';

$TOOLS_DIR = __DIR__;

// ---- Argumenty: --config=PATH, --renderer=mpdf|chrome, --print-config, ----
// ---- zbytek = filtr basename ---------------------------------------------
$argsIn           = array_slice($argv, 1);
$configPath       = null;
$printConfig      = false;
$rendererOverride = null;
$themeOverride    = null;
$suffixOverride   = null;
$positional       = [];
foreach ($argsIn as $a) {
    if (preg_match('/^--config=(.+)$/', $a, $m)) {
        $configPath = $m[1];
    } elseif (preg_match('/^--renderer=(.+)$/', $a, $m)) {
        $rendererOverride = strtolower(trim($m[1]));
    } elseif (preg_match('/^--theme=(.+)$/', $a, $m)) {
        $themeOverride = strtolower(trim($m[1]));
    } elseif (preg_match('/^--suffix=(.*)$/', $a, $m)) {
        $suffixOverride = trim($m[1]);
    } elseif ($a === '--print-config') {
        $printConfig = true;
    } else {
        $positional[] = $a;
    }
}

// ---- Načti konfiguraci: --config=  >  env MD2PDF_CONFIG  >  vedle skriptu ----
if ($configPath === null) {
    $configPath = getenv('MD2PDF_CONFIG') ?: (__DIR__ . DIRECTORY_SEPARATOR . 'md2pdf.config.php');
}
if (!is_file($configPath)) {
    fwrite(STDERR, "Konfigurační soubor nenalezen: {$configPath}\n");
    exit(1);
}
$CFG = require $configPath;
if (!is_array($CFG)) {
    fwrite(STDERR, "Konfigurace musí vracet pole (return [ ... ];): {$configPath}\n");
    exit(1);
}

// --renderer= z příkazové řádky přebíjí 'renderer' z configu (mpdf|chrome).
if ($rendererOverride !== null) {
    if (!in_array($rendererOverride, ['mpdf', 'chrome'], true)) {
        fwrite(STDERR, "Neznámý renderer: '{$rendererOverride}' (povolené: mpdf, chrome)\n");
        exit(1);
    }
    $CFG['renderer'] = $rendererOverride;
}

// --theme= a --suffix= z příkazové řádky přebíjejí config (užitečné, když se
// tentýž dokument sází ve dvou variantách vedle sebe).
if ($themeOverride !== null)  { $CFG['theme'] = $themeOverride; }
if ($suffixOverride !== null) { $CFG['output_suffix'] = $suffixOverride; }

// ---- Odvozené globální hodnoty -------------------------------------------
$SRC_DIR = realpath($CFG['source_dir'] ?? '');
if ($SRC_DIR === false) {
    fwrite(STDERR, "Zdrojový adresář neexistuje: " . ($CFG['source_dir'] ?? '(nezadán)') . "\n");
    exit(1);
}
$OUT_DIR = $CFG['output_dir'] ?: ($SRC_DIR . DIRECTORY_SEPARATOR . 'pdf');
// Přípona k názvu výstupního PDF (např. '-serious' → README-serious.pdf).
// Umožní vysázet tentýž zdroj ve dvou variantách vedle sebe bez přepsání.
$OUT_SUFFIX = preg_replace('/[^A-Za-z0-9._-]/', '', (string) ($CFG['output_suffix'] ?? ''));
$GLOB    = $CFG['glob']    ?? '*.md';
$AUTHOR  = $CFG['author']  ?? '';
$COMPANY = $CFG['company'] ?? '';
$BRAND   = $CFG['brand']   ?? '';

// --print-config: vypiš cesty pro externí runner (export-pdf.ps1) a skonči
if ($printConfig) {
    echo json_encode([
        'source_dir' => $SRC_DIR,
        'output_dir' => $OUT_DIR,
        'glob'       => $GLOB,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
}

@mkdir($OUT_DIR, 0775, true);

// =====================================================================
//  BAREVNÉ TÉMA (paleta)
//  Engine má dvě vestavěné varianty; vybírá se v configu klíčem 'theme'
//  (nebo přepínačem --theme=NAZEV):
//    'violet' (DEFAULT) — fialový branding, výrazný, prezentační
//    'serious'          — grafitově-černá s tlumeným vínovým akcentem;
//                         střízlivá „úřední/firemní" sazba (černá hlavička
//                         tabulky, šedé podklady, barva jen jako akcent)
//  Jednotlivé tokeny lze v configu přebít klíčem 'theme_colors' => [...].
// =====================================================================

// Interní značka tvrdého zalomení řádku uvnitř odstavce (CommonMark hard
// break: dvě mezery nebo `\` na konci řádku). Do textu se vkládá JEŠTĚ PŘED
// mdInline(), protože ta HTML escapuje — hotové `<br>` by se vypsalo doslova.
// Řídicí znak \x02 se v MD zdroji nevyskytuje, projde htmlspecialchars beze
// změny a žádný inline vzor (bold/kurzíva/kód/odkaz) ho nechytí.
const MD_HARD_BREAK = "\x02HB\x02";
const MD_HARD_BREAK_RE = '/ {2,}$|(?<!\\\\)\\\\$/';

const THEME_PALETTES = [

    // ---- fialová (původní branding) -----------------------------------
    'violet' => [
        'text'              => '#1f2937',  // základní text
        'muted'             => '#6b7280',  // popisky, patička, del
        'muted2'            => '#4b5563',  // poznámky pod čarou, TOC úroveň 2
        'border'            => '#d1d5db',  // linky, rámečky buněk
        'primary'           => '#4c1d95',  // nadpisy, strong, hlavička tabulky
        'primary_dark'      => '#5b21b6',  // H3, inline code, .lbl
        'primary_mid'       => '#6d28d9',  // H4–H6
        'accent'            => '#6c5ce7',  // akcent (čísla TOC, odkazy, fnref)
        'heading_rule'      => '#6c5ce7',  // linka pod H1 / titulkem obsahu
        'link'              => '#6c5ce7',
        'surface'           => '#f3f0ff',  // podklad inline kódu a calloutu
        'surface_border'    => '#e0d7fa',
        'table_zebra'       => '#faf8ff',  // sudé řádky tabulky
        'callout_bg'        => '#f3f0ff',
        'callout_border'    => '#6c5ce7',
        'warn_bg'           => '#fdf3ec',
        'warn_border'       => '#d97706',
        'warn_fg'           => '#b45309',
        'code_bg'           => '#1e1e2e',  // fenced code block
        'code_fg'           => '#cdd6f4',
        'cover_bg'          => '#4c1d95',  // titulka: plocha přes celou stranu
        'cover_rule'        => '#ede9fe',  // horní linka na titulce
        'cover_eyebrow'     => '#c4b5fd',
        'cover_purpose'     => '#e9d5ff',
        'cover_meta_label'  => '#c4b5fd',
        'cover_meta_value'  => '#ffffff',
        'cover_meta_border' => '#8b6fd0',
        'ok'                => '#16a34a',  // sémantické glyfy ✓ ✗ ● …
        'no'                => '#dc2626',
        'amber'             => '#d97706',
        'amber2'            => '#e08e0b',
        'info'              => '#2563eb',
        'info2'             => '#2f7fc9',
        'gray'              => '#9ca3af',
    ],

    // ---- serious: grafit + vínový akcent (střízlivá varianta) ----------
    'serious' => [
        'text'              => '#16181d',
        'muted'             => '#5f646c',
        'muted2'            => '#40454d',
        'border'            => '#c8ccd2',
        'primary'           => '#14161a',
        'primary_dark'      => '#23262c',
        'primary_mid'       => '#3a3f47',
        'accent'            => '#8f1d1d',
        'heading_rule'      => '#14161a',
        'link'              => '#8f1d1d',
        'surface'           => '#f2f3f5',
        'surface_border'    => '#dde0e4',
        'table_zebra'       => '#f6f7f8',
        'callout_bg'        => '#f2f3f5',
        'callout_border'    => '#14161a',
        'warn_bg'           => '#fdf2f2',
        'warn_border'       => '#8f1d1d',
        'warn_fg'           => '#8f1d1d',
        'code_bg'           => '#1c1e22',
        'code_fg'           => '#e3e6ea',
        // Titulka je světlejší grafit než text/tabulky — plná čerň působila
        // na celé straně těžce a vínová linka i bílé logo na ní zanikaly.
        'cover_bg'          => '#343b45',
        'cover_rule'        => '#8f1d1d',
        'cover_eyebrow'     => '#aeb6c0',
        'cover_purpose'     => '#dfe3e8',
        'cover_meta_label'  => '#aeb6c0',
        'cover_meta_value'  => '#ffffff',
        'cover_meta_border' => '#6d7580',
        'ok'                => '#1a7f37',
        'no'                => '#b3261e',
        'amber'             => '#a15c00',
        'amber2'            => '#a15c00',
        'info'              => '#1b4f8a',
        'info2'             => '#1b4f8a',
        'gray'              => '#9aa1ab',
    ],
];

// Rozřeš paletu: 'theme' z configu (default 'violet'), pak volitelné přebití
// jednotlivých tokenů přes 'theme_colors'. Neznámé jméno = tvrdá chyba (překlep
// v configu by jinak tiše vrátil default paletu).
$themeName = strtolower(trim((string) ($CFG['theme'] ?? 'violet')));
if ($themeName === '') { $themeName = 'violet'; }
if (!isset(THEME_PALETTES[$themeName])) {
    fwrite(STDERR, "Neznámé téma: '{$themeName}' (dostupná: " . implode(', ', array_keys(THEME_PALETTES)) . ")\n");
    exit(1);
}
$T = THEME_PALETTES[$themeName];
foreach ((array) ($CFG['theme_colors'] ?? []) as $k => $v) {
    if (isset($T[$k]) && is_string($v) && $v !== '') { $T[$k] = $v; }
}
$THEME_NAME = $themeName;

/** Barva z aktivní palety (pro použití mimo funkce s `global $T`). */
function tc(string $key): string
{
    global $T;
    return $T[$key] ?? '#000000';
}

// =====================================================================
//  Inline markdown (bold, italic, code, links) → HTML
// =====================================================================
function mdInline(string $s): string
{
    global $FN_ORDER;
    $s = htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    // 0) backslash-escapy (\* \_ \` \~ \# \[ …) → placeholder; obnoví se na konci
    //    DOSLOVNĚ, takže neaktivují žádné formátování.
    $escStore = [];
    $s = preg_replace_callback('/\\\\([\\\\`*_{}\[\]()#+\-.!~|])/', function ($m) use (&$escStore) {
        $i = count($escStore);
        $escStore[] = $m[1];
        return "\x01E{$i}\x02";
    }, $s);

    // 1) `code` spany do placeholderů (aby další regex nesahaly dovnitř)
    $codeStore = [];
    $s = preg_replace_callback('/`([^`]+)`/', function ($m) use (&$codeStore) {
        $i = count($codeStore);
        $codeStore[] = $m[1];
        return "\x01C{$i}\x02";
    }, $s);

    // 2) **bold** , ~~strike~~ , *italic* , _italic_
    $s = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $s);
    $s = preg_replace('/~~([^~]+)~~/', '<del>$1</del>', $s);
    $s = preg_replace('/(?<![\*\w])\*([^*\n]+)\*(?!\w)/', '<em>$1</em>', $s);
    $s = preg_replace('/(?<![A-Za-z0-9])_([^_\n]+)_(?![A-Za-z0-9])/', '<em>$1</em>', $s);

    // 3) reference poznámek pod čarou [^id] → horní index (jen když má definici)
    if (!empty($FN_ORDER)) {
        $s = preg_replace_callback('/\[\^([^\]]+)\]/', function ($m) use ($FN_ORDER) {
            $id = $m[1];
            if (!isset($FN_ORDER[$id])) { return $m[0]; }
            $n = $FN_ORDER[$id];
            return '<sup class="fnref" id="fnref-' . $n . '"><a href="#fn-' . $n . '">' . $n . '</a></sup>';
        }, $s);
    }

    // 4) autolink <https://…> (po htmlspecialchars jsou závorky &lt; &gt;)
    $s = preg_replace_callback('/&lt;(https?:\/\/[^\s]+?)&gt;/', function ($m) {
        return '<a href="' . $m[1] . '">' . $m[1] . '</a>';
    }, $s);

    // 5) [text](url) — externí odkaz jako stylovaný text (bez rozbitých URL)
    $s = preg_replace_callback('/\[([^\]]+)\]\(([^)]+)\)/', function ($m) {
        $text = $m[1];
        $href = trim($m[2]);
        // .md interní odkazy → jen text (žádné rozbité odkazy v PDF).
        // COMBINE režim (více .md → jeden PDF): cross-chapter .md odkaz se přepíše
        // na KLIKACÍ interní kotvu (#slug prvního H1 cílové kapitoly, případně
        // #slug uvedené sekce). Mimo combine (globální mapa není) zůstává původní
        // chování beze změny → 100% zpětná kompatibilita.
        if (preg_match('~\.md(#.*)?$~i', $href)) {
            $cmb = $GLOBALS['MD2PDF_COMBINE'] ?? null;
            if ($cmb && preg_match('~^([^#]+)\.md(?:#(.+))?$~i', $href, $hm)) {
                if (isset($hm[2]) && $hm[2] !== '') {
                    return '<a href="#' . mdSlug($hm[2]) . '">' . $text . '</a>';
                }
                $b = strtolower(pathinfo($hm[1], PATHINFO_FILENAME));
                if (!empty($cmb['bases'][$b])) {
                    return '<a href="#' . $cmb['bases'][$b] . '">' . $text . '</a>';
                }
            }
            return '<span class="xref">' . $text . '</span>';
        }
        if (preg_match('~^https?://~i', $href)) {
            return '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . $text . '</a>';
        }
        // interní kotva (#sekce) → KLIKACÍ odkaz; slug normalizuj přes mdSlug,
        // ať sedí na id nadpisu (GitHub-style kotvy s emoji / vedoucí pomlčkou).
        if ($href !== '' && $href[0] === '#') {
            return '<a href="#' . mdSlug(substr($href, 1)) . '">' . $text . '</a>';
        }
        return '<span class="xref">' . $text . '</span>';
    }, $s);

    // 6) vrať code spany
    $s = preg_replace_callback('/\x01C(\d+)\x02/', function ($m) use ($codeStore) {
        return '<code>' . $codeStore[(int) $m[1]] . '</code>';
    }, $s);

    // 7) vrať escapy DOSLOVNĚ (escapovaný znak už neformátuje)
    $s = preg_replace_callback('/\x01E(\d+)\x02/', function ($m) use ($escStore) {
        return htmlspecialchars($escStore[(int) $m[1]], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }, $s);

    return $s;
}

// =====================================================================
//  Poznámky pod čarou: vyřízni definice '[^id]: text', očísluj reference dle
//  pořadí výskytu. Vrací ['body'=>bez-definic, 'defs'=>[id=>text], 'order'=>[id=>n]].
// =====================================================================
function preprocessFootnotes(string $body): array
{
    $defs  = [];
    $lines = preg_split('/\r\n|\r|\n/', $body);
    $out   = [];
    foreach ($lines as $l) {
        if (preg_match('/^\[\^([^\]]+)\]:\s?(.*)$/', $l, $m)) {
            $defs[$m[1]] = $m[2];
        } else {
            $out[] = $l;
        }
    }
    $bodyNoDefs = implode("\n", $out);

    $order = [];
    if ($defs && preg_match_all('/\[\^([^\]]+)\]/', $bodyNoDefs, $mm)) {
        $n = 0;
        foreach ($mm[1] as $id) {
            if (isset($defs[$id]) && !isset($order[$id])) { $order[$id] = ++$n; }
        }
    }
    return ['body' => $bodyNoDefs, 'defs' => $defs, 'order' => $order];
}

// Vyrenderuj sekci poznámek pod čarou (na konec dokumentu).
function renderFootnotesHtml(array $order, array $defs): string
{
    if (!$order) { return ''; }
    asort($order);
    $h = '<hr class="fn-sep" />' . "\n" . '<div class="footnotes"><ol>' . "\n";
    foreach ($order as $id => $n) {
        $h .= '<li id="fn-' . $n . '">' . mdInline($defs[$id])
            . ' <a class="fn-back" href="#fnref-' . $n . '">&#8617;</a></li>' . "\n";
    }
    $h .= '</ol></div>' . "\n";
    return $h;
}

// =====================================================================
//  Slug pro nadpisové anchory
// =====================================================================
function mdSlug(string $s): string
{
    $s = mb_strtolower(trim($s), 'UTF-8');
    if (function_exists('iconv')) {
        $tr = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        if ($tr !== false) {
            $s = $tr;
        }
    }
    $s = preg_replace('/[^a-z0-9\s-]/', '', $s);
    $s = preg_replace('/[\s_]+/', '-', $s);
    $s = preg_replace('/-+/', '-', $s);
    return trim($s, '-');
}

// =====================================================================
//  Markdown → HTML (řádkový parser; spojuje hard-wrap řádky do odstavců)
//
//  Vrací: ['html' => string, 'toc' => array, 'maxCodeWidth' => int]
// =====================================================================
function mdToHtml(string $md): array
{
    global $CFG;
    $warnKw = $CFG['warn_keywords'] ?? ['⚠', 'POZOR', 'Upozorn', 'Pozor', 'Varov'];
    $warnRe = '/(' . implode('|', array_map(fn ($k) => preg_quote($k, '/'), $warnKw)) . ')/u';

    $lines = preg_split('/\r\n|\r|\n/', $md);

    $html         = '';
    $toc          = [];
    $maxCodeWidth = 0;

    $paragraph   = [];
    $listStack   = [];           // [['indent'=>int,'type'=>'ul'|'ol'], ...]
    $pendingLi   = false;
    $liRaw       = null;         // buffer surového MD textu otevřené <li> (inline render až při flush)
    $liPre       = '';           // prefix HTML uvnitř <li> (např. checkbox span)
    $bqLines     = [];           // surové řádky uvnitř blockquote (callout)
    $inBq        = false;
    $tableRows   = [];
    $tableAligns = [];
    $tableCols   = [];           // volitelné šířky sloupců z direktivy <!-- cols: 5 40 10 ... -->
    $inTable     = false;
    $inCode      = false;
    $codeFenceLen = 0;        // délka otevíracího plotu (``` vs ````) — CommonMark nesting
    $codeLines   = [];

    $headingCounter = 0;
    $firstH1Done    = false;
    $firstH2Done    = false;
    $chapterBreak   = $CFG['chapter_page_break'] ?? true;  // zlom před každou kapitolou (H1/H2)
    // H2 zlom lze řídit odděleně (combine režim: H1 = kapitola se zlomem, H2 =
    // sekce uvnitř BEZ zlomu). Když není zadán, dědí z chapter_page_break →
    // beze změny pro stávající jednodokumentové configy.
    $h2Break        = $CFG['h2_page_break'] ?? $chapterBreak;
    // Které úrovně nadpisů jdou do TOC (default H2+H3 = stávající chování).
    $tocLevels      = $CFG['toc_levels'] ?? [2, 3];

    // ---- flush helpery -------------------------------------------------
    $flushPara = function () use (&$paragraph, &$html) {
        if (!$paragraph) { return; }
        $text = implode(' ', $paragraph);
        // Tvrdé zalomení: značka byla přilepena na konec řádku, spojovací mezera
        // za ní je navíc → pryč, ať <br> nezačíná mezerou. Značka na úplném konci
        // odstavce nedává smysl (za ní už nic není) → zahodit.
        $text = str_replace(MD_HARD_BREAK . ' ', MD_HARD_BREAK, $text);
        while (substr($text, -strlen(MD_HARD_BREAK)) === MD_HARD_BREAK) {
            $text = substr($text, 0, -strlen(MD_HARD_BREAK));
        }
        // Popisek obrázku: samostatný kurzívový řádek hned za <figure> → vycentrovat.
        $afterFig = (substr(rtrim($html), -11) === '<!--/fig-->');
        $t = trim($text);
        $isCaption = $afterFig && count($paragraph) === 1
            && (preg_match('/^\*[^*]+\*$/u', $t) || preg_match('/^_[^_]+_$/u', $t));
        $inline = str_replace(MD_HARD_BREAK, '<br>', mdInline($text));
        $html .= ($isCaption ? '<p class="fig-cap">' : '<p>') . $inline . "</p>\n";
        $paragraph = [];
    };

    // Inline render obsahu <li> se odkládá až sem (přes $liRaw), aby tučný/kurzíva
    // text mohl přesahovat přes zalomený (soft-wrap) řádek list-itemu. Volá se
    // VŽDY před zápisem </li> a před otevřením vnořeného seznamu uvnitř <li>.
    $flushLiContent = function () use (&$html, &$liRaw, &$liPre) {
        if ($liRaw !== null) {
            $html .= $liPre . mdInline($liRaw);
            $liRaw = null;
            $liPre = '';
        }
    };

    $emitLi = function (int $indent, string $type, string $text) use (&$listStack, &$html, &$pendingLi, &$liRaw, &$liPre, $flushLiContent) {
        while ($listStack && end($listStack)['indent'] > $indent) {
            if ($pendingLi) { $flushLiContent(); $html .= "</li>\n"; $pendingLi = false; }
            $top = array_pop($listStack);
            $html .= "</{$top['type']}>\n";
            if ($listStack) { $pendingLi = true; }
        }
        $top = $listStack ? end($listStack) : null;
        if ($top && $top['indent'] === $indent) {
            if ($top['type'] !== $type) {
                if ($pendingLi) { $flushLiContent(); $html .= "</li>\n"; }
                array_pop($listStack);
                $html .= "</{$top['type']}>\n<{$type}>\n";
                $listStack[] = ['indent' => $indent, 'type' => $type];
            } else {
                if ($pendingLi) { $flushLiContent(); $html .= "</li>\n"; }
            }
        } else {
            // otevírá se nový/hlubší seznam — nejdřív dorenderuj text rodičovské <li>
            $flushLiContent();
            $html .= "<{$type}>\n";
            $listStack[] = ['indent' => $indent, 'type' => $type];
        }
        // checkbox list:  - [ ] / - [x]  — obsah se bufferuje, render až při flush
        if (preg_match('/^\[([ xX])\]\s+(.*)$/', $text, $cm)) {
            $box = (strtolower($cm[1]) === 'x') ? '&#9745;' : '&#9744;'; // ☑ / ☐
            $html .= '  <li class="task"><span class="cb">' . $box . '</span> ';
            $liPre = '';
            $liRaw = $cm[2];
        } else {
            $html .= '  <li>';
            $liPre = '';
            $liRaw = $text;
        }
        $pendingLi = true;
    };

    $flushList = function () use (&$listStack, &$html, &$pendingLi, $flushLiContent) {
        while ($listStack) {
            if ($pendingLi) { $flushLiContent(); $html .= "</li>\n"; $pendingLi = false; }
            $top = array_pop($listStack);
            $html .= "</{$top['type']}>\n";
            $pendingLi = $listStack ? true : false;
        }
        $pendingLi = false;
    };

    // Callout box: blockquote může obsahovat ### nadpis, seznam, odstavce.
    // Rekurzivně se zpracuje vnitřek (bez další úrovně blockquote).
    $flushBq = function () use (&$inBq, &$bqLines, &$html, &$toc, $warnRe) {
        if (!$inBq) { return; }
        $inner = implode("\n", $bqLines);
        // detekce „varovného" callout boxu (klíčová slova z configu)
        $isWarn = (bool) preg_match($warnRe, $inner);
        $cls = $isWarn ? 'callout callout-warn' : 'callout';
        // rekurzivní render vnitřku (nadpisy uvnitř callout NEjdou do TOC)
        $sub = mdToHtml($inner);
        $html .= '<div class="' . $cls . '">' . "\n" . $sub['html'] . "</div>\n";
        $inBq = false;
        $bqLines = [];
    };

    $flushTable = function () use (&$inTable, &$tableRows, &$tableAligns, &$tableCols, &$html) {
        if (!$inTable || count($tableRows) < 1) {
            // pozor: $tableCols se NEmaže — direktiva <!-- cols: … --> smí stát
            // před tabulkou oddělená prázdným řádkem (ten sem taky doběhne)
            $inTable = false; $tableRows = []; $tableAligns = [];
            return;
        }
        $header = $tableRows[0];
        $body   = array_slice($tableRows, 1);
        $cols   = count($header);
        $html  .= "<table class=\"md-tab\">\n";
        // Volitelné šířky sloupců (relativní váhy) — table-layout:fixed je jinak dělí rovnoměrně
        if ($tableCols) {
            $w = array_slice(array_map('floatval', $tableCols), 0, $cols);
            while (count($w) < $cols) { $w[] = 1.0; }
            $sum = array_sum($w);
            if ($sum > 0) {
                $html .= "<colgroup>";
                foreach ($w as $ww) {
                    $html .= '<col style="width:' . round($ww / $sum * 100, 3) . '%" />';
                }
                $html .= "</colgroup>\n";
            }
        }
        $html  .= "<thead><tr>";
        foreach ($header as $i => $cell) {
            $a = $tableAligns[$i] ?? 'left';
            $html .= '<th style="text-align:' . $a . '">' . mdInline(trim($cell)) . '</th>';
        }
        $html .= "</tr></thead>\n<tbody>\n";
        foreach ($body as $row) {
            $html .= '<tr>';
            for ($i = 0; $i < $cols; $i++) {
                $cell = $row[$i] ?? '';
                $a = $tableAligns[$i] ?? 'left';
                $html .= '<td style="text-align:' . $a . '">' . mdInline(trim($cell)) . '</td>';
            }
            $html .= "</tr>\n";
        }
        $html .= "</tbody></table>\n";
        $inTable = false; $tableRows = []; $tableAligns = []; $tableCols = [];
    };

    // ---- hlavní smyčka -------------------------------------------------
    for ($lineIdx = 0, $lineCnt = count($lines); $lineIdx < $lineCnt; $lineIdx++) {
        $line = $lines[$lineIdx];
        // Fenced code block — s podporou VNOŘENÝCH plotů dle CommonMark:
        // ````vnejsi blok smí obsahovat ``` vnitřní; zavírá jen plot s >= délkou
        // otevíracího a bez dalšího obsahu na řádku.
        if (preg_match('/^\s*(`{3,})(.*)$/', $line, $fm)) {
            $fenceLen = strlen($fm[1]);
            if (!$inCode) {
                $flushPara(); $flushList(); $flushBq(); $flushTable();
                $inCode = true; $codeFenceLen = $fenceLen; $codeLines = [];
                continue;
            }
            if ($fenceLen >= $codeFenceLen && trim($fm[2]) === '') {
                $inCode = false;
                foreach ($codeLines as $cl) {
                    $w = mb_strlen($cl, 'UTF-8');
                    // Řádek širší než ~120 znaků se na stránku nevejde ani při
                    // minimálním písmu → zalomí se (pre-wrap), takže NEŘÍDÍ auto-fit
                    // (jinak by jediný dlouhý DNS/base64 token srazil písmo kódu
                    // v celém dokumentu a přetečením zmenšil celou stránku).
                    if ($w > 120) { continue; }
                    if ($w > $maxCodeWidth) { $maxCodeWidth = $w; }
                }
                // POZOR: žádný vnořený <code> — mPDF neumí font-family:inherit a obsah
                // <code> by spadl do výchozího proporcionálního fontu (rozbité diagramy).
                $code = htmlspecialchars(implode("\n", $codeLines), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $html .= "<pre class=\"code-block\">{$code}</pre>\n";
                $codeLines = [];
                continue;
            }
            // kratší/nečistý plot uvnitř bloku = obsah (vnořený markdown příklad)
            $codeLines[] = $line;
            continue;
        }
        if ($inCode) { $codeLines[] = $line; continue; }

        $trim = trim($line);

        // Prázdný řádek → flush odstavce/listu/tabulky (blockquote se sbírá dál
        // jen pokud následuje další '>' – jinak se uzavře)
        if ($trim === '') {
            $flushPara();
            $flushList();
            $flushTable();
            // blockquote NEflushovat na prázdném řádku UVNITŘ? V těchto docech
            // jsou callouty souvislé; prázdný řádek callout ukončí.
            $flushBq();
            continue;
        }

        // Horizontal rule
        if (preg_match('/^---+$/', $trim) || preg_match('/^\*\*\*+$/', $trim)) {
            $flushPara(); $flushList(); $flushBq(); $flushTable();
            $html .= "<hr />\n";
            continue;
        }

        // Image ![alt](src)
        if (preg_match('/^!\[([^\]]*)\]\(([^)]+)\)\s*$/', $trim, $m)) {
            $flushPara(); $flushList(); $flushBq(); $flushTable();
            $alt = htmlspecialchars($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $src = $m[2];
            global $SRC_DIR;
            if (!preg_match('~^([a-z]+:|/)~i', $src)) {
                $src = $SRC_DIR . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $src);
            }
            $srcH = htmlspecialchars($src, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $html .= '<div class="fig"><img src="' . $srcH . '" alt="' . $alt . '" />';
            if ($alt !== '') { $html .= '<div class="fig-caption">' . $alt . '</div>'; }
            // marker pro flushPara: následující samostatný kurzívový řádek = popisek (vycentruje se)
            $html .= "</div><!--/fig-->\n";
            continue;
        }

        // Headings
        if (preg_match('/^(#{1,6})\s+(.*)$/', $trim, $m)) {
            $flushPara(); $flushList(); $flushBq(); $flushTable();
            $level = strlen($m[1]);
            $raw   = rtrim($m[2]);
            $text  = mdInline($raw);
            $id    = mdSlug($raw);
            $cls   = '';
            // H1 začíná novou stranou — kromě prvního H1 (ten je hned za titulním blokem)
            if ($level === 1) {
                if ($firstH1Done && $chapterBreak) { $cls = ' class="pb"'; }
                $firstH1Done = true;
            }
            // Každá kapitola (H2) začíná na nové stránce — kromě první (tělo už začíná
            // na čerstvé stránce za obsahem; break by nechal skoro prázdnou stranu jen
            // s úvodním metablokem). mPDF break neaplikuje, je-li už na začátku stránky,
            // takže nevznikají prázdné stránky ani po H1 zlomu.
            if ($level === 2) {
                if ($firstH2Done && $h2Break) { $cls = ' class="pb"'; }
                $firstH2Done = true;
            }
            $headingCounter++;
            $idAttr = $id !== '' ? ' id="' . $id . '"' : '';
            // POZN: kromě id přidej i <a name> — mPDF interní odkazy (#kotva)
            // resolvuje přes name, ne přes id (Chrome bere obojí).
            $anchor = $id !== '' ? '<a name="' . $id . '"></a>' : '';
            $html  .= "<h{$level}{$idAttr}{$cls}>{$anchor}{$text}</h{$level}>\n";
            if (in_array($level, $tocLevels, true)) {
                $toc[] = ['level' => $level, 'text' => $raw, 'slug' => $id];
            }
            continue;
        }

        // Blockquote (sbírá surové vnitřní řádky vč. '> ###', '> 1.', '> -')
        if (preg_match('/^>\s?(.*)$/', $line, $m)) {
            $flushPara(); $flushList(); $flushTable();
            $inBq = true;
            $bqLines[] = $m[1];
            continue;
        }

        // Ruční zlom stránky: <!-- pagebreak -->
        if (preg_match('~^<!--\s*pagebreak\s*-->$~i', $trim)) {
            $flushPara(); $flushList(); $flushBq(); $flushTable();
            $html .= "<div class=\"pb\"></div>\n";
            continue;
        }

        // Direktiva šířek sloupců pro NÁSLEDUJÍCÍ tabulku: <!-- cols: 5 40 10 10 10 15 -->
        // Hodnoty jsou relativní váhy (nemusí dávat 100), oddělené mezerou/čárkou.
        if (preg_match('~^<!--\s*cols\s*:\s*([0-9.,\s]+?)\s*-->$~', $trim, $mCols)) {
            $flushPara(); $flushList();
            if ($inTable) { $flushTable(); }
            $tableCols = preg_split('/[\s,]+/', trim($mCols[1]), -1, PREG_SPLIT_NO_EMPTY);
            continue;
        }

        // GFM tabulka — rozpoznej jen REÁLNOU tabulku, ne řádek, který '|' jen
        // obsahuje uvnitř textu (např. "read|read_write" v odrážce). Pravidla:
        //  • oddělovací řádek (---) když už máme header → nastav zarovnání,
        //  • tělo už otevřené tabulky → další řádek,
        //  • header řádek → JEN když HNED následuje oddělovací řádek (GFM).
        if (strpos($trim, '|') !== false) {
            $stripped = preg_replace('/^\||\|$/', '', $trim);
            $cells    = array_map('trim', explode('|', $stripped));
            $isSep    = (count($cells) > 0) && !array_filter($cells, function ($c) {
                return !preg_match('/^:?-{2,}:?$/', $c);
            });
            if ($isSep && count($tableRows) >= 1) {
                $tableAligns = [];
                foreach ($cells as $c) {
                    if (preg_match('/^:.*:$/', $c))      { $tableAligns[] = 'center'; }
                    elseif (preg_match('/^.*:$/', $c))   { $tableAligns[] = 'right'; }
                    else                                 { $tableAligns[] = 'left'; }
                }
                $inTable = true;
                continue;
            }
            $isTableRow = $inTable;
            if (!$isTableRow) {   // header je tabulka jen když další řádek je oddělovač
                $nextTrim = ($lineIdx + 1 < $lineCnt) ? trim($lines[$lineIdx + 1]) : '';
                if ($nextTrim !== '' && strpos($nextTrim, '|') !== false) {
                    $nc = array_map('trim', explode('|', preg_replace('/^\||\|$/', '', $nextTrim)));
                    $isTableRow = ($nc && !array_filter($nc, function ($c) {
                        return !preg_match('/^:?-{2,}:?$/', $c);
                    }));
                }
            }
            if ($isTableRow) {
                $flushPara(); $flushList();
                $tableRows[] = $cells;
                $inTable = true;
                continue;
            }
            // jinak: '|' je jen text → propadne na běžné zpracování (list/odstavec)
        }
        if ($inTable) { $flushTable(); }

        // Unordered / nested list
        if (preg_match('/^(\s*)[-*+]\s+(.*)$/', $line, $m)) {
            $flushPara();
            $emitLi(strlen($m[1]), 'ul', $m[2]);
            continue;
        }

        // Ordered list (i „15a." styl) + nested
        if (preg_match('/^(\s*)\d+[a-z]?[.)]\s+(.*)$/', $line, $m)) {
            $flushPara();
            $emitLi(strlen($m[1]), 'ol', $m[2]);
            continue;
        }

        // Pokračování list-item (indentovaný text bez bulletu) — připoj k bufferu
        // surového textu <li>, aby inline formátování (tučné/kurzíva/odkaz) mohlo
        // přesahovat přes zalomený řádek. Fallback na přímý render, kdyby buffer chyběl.
        if ($listStack && $pendingLi && preg_match('/^\s{2,}(\S.*)$/', $line, $m)) {
            if ($liRaw !== null) {
                $liRaw .= ' ' . trim($m[1]);
            } else {
                $html .= ' ' . mdInline(trim($m[1]));
            }
            continue;
        }

        // Běžný odstavec
        $flushList();
        // Řádek začínající bold LABELEM s dvojtečkou (**Auth:** / **J1 — …:** apod.)
        // = nová logická řádka → samostatný odstavec (jinak by se skupiny slily).
        // POZOR: nesmí chytat běžné pokračování věty, které po hard-wrapu náhodou
        // začíná tučným textem (`**s odkazem na něco** …`) — proto se vyžaduje
        // dvojtečka těsně před uzavíracími hvězdičkami.
        // Druhý labelový vzor: `**E7 Chat** — popis…` (bold + pomlčka) — typicky
        // definiční seznamy (akceptační kritéria). Běžné věty takto nezačínají.
        if ($paragraph && preg_match('/^\*\*[^*]+(?::\*\*|\*\*\s+—)/u', $trim)) {
            $flushPara();
        }
        // Tvrdé zalomení uvnitř odstavce (CommonMark): dvě a více mezer NEBO `\`
        // na konci řádku. Typický případ jsou podpisy a adresní bloky, kde by
        // spojení do jednoho odstavce bylo špatně. Značku řeší $flushPara().
        if (preg_match(MD_HARD_BREAK_RE, rtrim($line, "\r\n"))) {
            $paragraph[] = rtrim($trim, '\\') . MD_HARD_BREAK;
        } else {
            $paragraph[] = $trim;
        }
    }

    $flushPara(); $flushList(); $flushBq(); $flushTable();

    return ['html' => $html, 'toc' => $toc, 'maxCodeWidth' => $maxCodeWidth];
}

// =====================================================================
//  Emoji / symboly → náhrady (dle skutečného pokrytí DejaVu)
//  Ponecháno (font je má): → ← ↔ ★ ✓ ✗ ✚ ⚠ ≈ − ≥ ≤ ∩ a box-drawing.
//  Nahrazeno (font NEmá – SMP/emoji plane): ✅ ❌ 🔶 🔷 ⭐ ️(VS16)
// =====================================================================
// Konfigurovatelné DOSLOVNÉ náhrady textu z configu. Bez klíčů vrací vstup beze
// změny → no-op, plně zpětně kompatibilní.
//   'normalize_dashes' => true    dlouhé pomlčky (‒ – — ―) → spojovník '-'
//   'text_replace' => ['z'=>'na'] náhrady v TEXTU dokumentu (tělo, TOC, titul);
//                                 klíč = hledaný řetězec, hodnota = náhrada.
//   'text_replace_mermaid'        náhrady ve ZDROJI mermaid diagramů — vědomě
//                                 oddělené, protože obecná náhrada nad syntaxí
//                                 diagram rozbije (např. '->' rozseká '-->').
//
// Vstupní body (podle domény, ne jeden univerzální):
//   configTextReplaceHtml()    — vygenerované HTML (tělo/TOC): matchuje i
//                                HTML-escapovanou podobu klíče ('->' i '-&gt;').
//   configTextReplaceText()    — holý text (titul, hlavička, PDF metadata).
//   configTextReplaceMermaid() — zdroj diagramu: JEN normalize_dashes
//                                (+ volitelný 'text_replace_mermaid').
const CFG_DASH_MAP = [
    "\u{2012}" => '-',   // FIGURE DASH (‒)
    "\u{2013}" => '-',   // EN DASH (–)
    "\u{2014}" => '-',   // EM DASH (—)
    "\u{2015}" => '-',   // HORIZONTAL BAR (―)
];

// Náhrady z configu → normalizovaná mapa pro strtr. Numerické klíče PHP
// přetypuje na int, proto (string) — jinak by 'text_replace' => ['2024'=>…]
// tiše nefungovalo.
function configReplaceMap(string $key): array
{
    global $CFG;
    $map = [];
    foreach (($CFG[$key] ?? []) as $from => $to) {
        $from = (string) $from;
        if ($from !== '' && is_scalar($to)) {
            $map[$from] = (string) $to;
        }
    }
    return $map;
}

function configTextReplaceText(string $s): string
{
    global $CFG;
    $map = empty($CFG['normalize_dashes']) ? [] : CFG_DASH_MAP;
    $map = configReplaceMap('text_replace') + $map;
    return $map ? strtr($s, $map) : $s;
}

function configTextReplaceHtml(string $html): string
{
    global $CFG;
    $map = empty($CFG['normalize_dashes']) ? [] : CFG_DASH_MAP;
    $map = configReplaceMap('text_replace') + $map;
    // Tělo prošlo htmlspecialchars(), takže '->' je v HTML '-&gt;'. Zaregistruj
    // i escapovanou podobu klíče, jinak by náhrada v textu tiše nikdy nesedla.
    foreach ($map as $from => $to) {
        $from = (string) $from;   // numerický klíč pole je int, viz configReplaceMap()
        $esc  = htmlspecialchars($from, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($esc !== $from && !isset($map[$esc])) { $map[$esc] = $to; }
    }
    return $map ? strtr($html, $map) : $html;
}

function configTextReplaceMermaid(string $src): string
{
    global $CFG;
    $map = empty($CFG['normalize_dashes']) ? [] : CFG_DASH_MAP;
    $map = configReplaceMap('text_replace_mermaid') + $map;
    return $map ? strtr($src, $map) : $src;
}

function applyGlyphSubstitutions(string $html): string
{
    global $CFG;
    // Náhrady z configu JAKO PRVNÍ — aby klíč mohl sedět i na syrový emoji znak
    // a config tak směl přebít výchozí glyph substituce; vložená hodnota pak
    // projde stejnou font-safety pipeline (mapa níže + pojistka na konci).
    $html = configTextReplaceHtml($html);
    $tip  = htmlspecialchars($CFG['strings']['label_tip']  ?? 'TIP:',  ENT_QUOTES, 'UTF-8');
    $note = htmlspecialchars($CFG['strings']['label_note'] ?? 'POZN:', ENT_QUOTES, 'UTF-8');
    $map = [
        // Spojovníky/mezery, které primární font (Montserrat) nemá → v mPDF se
        // vykreslí jako prázdný box (tofu) a navíc rozbijí justifikaci řádku
        // (zdvojený/přeházený text). Vizuálně bezpečné náhrady; platí pro oba
        // renderery, takže výstup chrome i mPDF je konzistentní.
        "\u{2011}" => '-',          // NON-BREAKING HYPHEN (‑) → hyphen-minus
        "\u{2010}" => '-',          // HYPHEN (‐) → hyphen-minus
        "\u{00AD}" => '',            // SOFT HYPHEN — odstranit
        "\u{202F}" => "\u{00A0}",   // NARROW NO-BREAK SPACE → NBSP
        "\u{2705}" => '<span class="g-ok">&#10003;</span>',   // ✅ → ✓ (zeleně)
        "\u{274C}" => '<span class="g-no">&#10007;</span>',   // ❌ → ✗ (červeně)
        "\u{2B50}" => '&#9733;',                              // ⭐ → ★
        "\u{1F536}" => '<span class="g-ph2">&#9670;</span>',  // 🔶 → ◆ (oranžově)
        "\u{1F537}" => '<span class="g-ph3">&#9670;</span>',  // 🔷 → ◆ (modře)
        "\u{FE0F}" => '',                                      // VS-16 — odstranit
        "\u{FE0E}" => '',                                      // VS-15 — odstranit
        // ⚠ vysázej explicitně ze záložního fontu — mPDF ho jinak renderuje
        // DVOJITĚ (prázdný box z primárního fontu + triangl z DejaVu).
        "\u{26A0}" => '<span class="g-warn">&#9888;</span>',
        // varovné/info štítky (kdyby se vyskytly mimo callout)
        "\u{1F4A1}" => '<strong class="lbl">' . $tip . '</strong>',   // 💡
        "\u{2139}"  => '<strong class="lbl">' . $note . '</strong>',  // ℹ
        // barevné stavové puntíky (legendy stavů) — emoji plane, font je nemá;
        // přepiš na barevné ● / ○ (ty font má a jsou v keep-listu níže)
        "\u{1F7E2}" => '<span class="g-dot g-dot-green">&#9679;</span>',  // 🟢
        "\u{1F7E1}" => '<span class="g-dot g-dot-amber">&#9679;</span>',  // 🟡
        "\u{1F7E0}" => '<span class="g-dot g-dot-amber">&#9679;</span>',  // 🟠
        "\u{1F534}" => '<span class="g-dot g-dot-red">&#9679;</span>',    // 🔴
        "\u{1F535}" => '<span class="g-dot g-dot-blue">&#9679;</span>',   // 🔵
        "\u{26AB}"  => '<span class="g-dot">&#9679;</span>',              // ⚫
        "\u{26AA}"  => '<span class="g-dot g-dot-gray">&#9675;</span>',   // ⚪
        "\u{1F4E5}" => '&#8595;',                                          // 📥 → ↓
    ];
    $html = strtr($html, $map);

    // Pojistka: jakýkoli zbylý znak z emoji plane (1F000+) nebo dingbats,
    // který DejaVu nemá, odstraníme — kromě explicitně povolených.
    $keep = ['→','←','↔','↑','↓','★','☆','✓','✗','✚','⚠','≈','−','≥','≤','∩',
             '◆','◇','■','□','●','○','►','◄','▼','▲','▶','◀','·','–','—','…',
             '☑','☐'];
    $keepSet = array_flip($keep);
    $html = preg_replace_callback(
        '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE00}-\x{FE0F}]/u',
        function ($m) use ($keepSet) {
            return isset($keepSet[$m[0]]) ? $m[0] : '';
        },
        $html
    );
    return $html;
}

// =====================================================================
//  Parse úvodního „> **Verze:** X · **Datum:** Y · **Autor:** Z" bloku
// =====================================================================
function parseMeta(string $md): array
{
    global $CFG;
    $L    = $CFG['source_meta_labels'] ?? [];
    $lVer = preg_quote($L['version'] ?? 'Verze', '/');
    $lDat = preg_quote($L['date']    ?? 'Datum', '/');
    $lAut = preg_quote($L['author']  ?? 'Autor', '/');
    $lUce = preg_quote($L['purpose'] ?? 'Účel',  '/');

    $meta = ['version' => null, 'date' => null, 'docAuthor' => null, 'purpose' => null];
    // sloučit prvních ~12 řádků blockquote
    $lines = preg_split('/\r\n|\r|\n/', $md);
    $bq = [];
    foreach ($lines as $l) {
        if (preg_match('/^>\s?(.*)$/', $l, $m)) {
            $bq[] = $m[1];
        } elseif ($bq) {
            // první ne-blockquote řádek po startu metadat ukončí čtení záhlaví,
            // ale jen pokud už máme verzi
            if (isset($meta['_started'])) break;
        }
        if (count($bq) > 14) break;
    }
    $head = implode("\n", $bq);

    if (preg_match('/(?:\*\*)?' . $lVer . ':(?:\*\*)?\s*([^·\n]+?)(?:\s*·|\n|$)/u', $head, $m)) {
        $meta['version'] = trim($m[1]);
    }
    if (preg_match('/(?:\*\*)?' . $lDat . ':(?:\*\*)?\s*([^·\n]+?)(?:\s*·|\n|$)/u', $head, $m)) {
        $meta['date'] = trim($m[1]);
    }
    if (preg_match('/(?:\*\*)?' . $lAut . ':(?:\*\*)?\s*([^·\n]+?)(?:\s*·|\n|$)/u', $head, $m)) {
        $meta['docAuthor'] = trim($m[1]);
    }
    // Účel: vícerádkový — sbírej pokračovací řádky, dokud věta nekončí
    // tečkou/!/? nebo nenarazíme na další **Label:** řádek (max 4 řádky).
    $bqN = count($bq);
    for ($k = 0; $k < $bqN; $k++) {
        if (preg_match('/^(?:\*\*)?' . $lUce . ':(?:\*\*)?\s*(.*)$/u', $bq[$k], $m)) {
            $parts = [trim($m[1])];
            for ($j = $k + 1; $j < $bqN && count($parts) < 4; $j++) {
                $nl = trim($bq[$j]);
                if ($nl === '' || preg_match('/^\*\*[^*]+:\*\*/u', $nl)) { break; }
                // už máme ukončenou větu? pak nepokračuj
                $acc = implode(' ', $parts);
                if (preg_match('/[.!?]\**\s*$/u', $acc)) { break; }
                $parts[] = $nl;
            }
            $meta['purpose'] = trim(implode(' ', $parts));
            break;
        }
    }
    return $meta;
}

// =====================================================================
//  Vyřízni úvodní H1 a meta-blockquote z těla (jdou do titulního bloku)
//  Vrací: ['title' => string, 'body' => string-bez-H1-a-meta]
// =====================================================================
function splitTitle(string $md): array
{
    global $CFG;
    $lines = preg_split('/\r\n|\r|\n/', $md);
    $title = null;
    $out   = [];
    $i = 0;
    $n = count($lines);

    // 1) první neprázdný řádek = H1
    while ($i < $n && trim($lines[$i]) === '') { $i++; }
    if ($i < $n && preg_match('/^#\s+(.*)$/', trim($lines[$i]), $m)) {
        $title = trim($m[1]);
        $i++;
    }
    // 2) přeskoč prázdné
    while ($i < $n && trim($lines[$i]) === '') { $i++; }
    // 3) přeskoč úvodní meta-blockquote (souvislé '>' řádky)
    //    Režim 'keep' (config) blockquote NEodřízne — zůstane v těle jako callout
    //    (pro dokumenty, kde úvodní blockquote není metablok, ale obsah).
    if (($CFG['lead_blockquote'] ?? 'meta') !== 'keep'
        && $i < $n && preg_match('/^>\s?/', trim($lines[$i]))) {
        while ($i < $n && (preg_match('/^>\s?/', $lines[$i]) || trim($lines[$i]) === '')) {
            // ukonči, pokud po prázdném řádku NEnásleduje další '>'
            if (trim($lines[$i]) === '') {
                // koukni dopředu
                $j = $i + 1;
                while ($j < $n && trim($lines[$j]) === '') { $j++; }
                if ($j >= $n || !preg_match('/^>\s?/', $lines[$j])) { $i++; break; }
            }
            $i++;
        }
    }
    // zbytek = tělo
    for (; $i < $n; $i++) { $out[] = $lines[$i]; }

    $default = $CFG['strings']['default_title'] ?? 'Dokument';
    return ['title' => $title ?? $default, 'body' => implode("\n", $out)];
}

// =====================================================================
//  CSS — barvy jdou z aktivní palety ($T, viz THEME_PALETTES nahoře).
//  Rozvržení/typografie je pro všechna témata SPOLEČNÁ; téma mění jen barvy.
// =====================================================================
function buildCss(float $tableFontPt, float $codeFontPt): string
{
    global $T;
    $tf = number_format($tableFontPt, 1);
    $cf = number_format($codeFontPt, 1);
    return <<<CSS
body {
  font-family: "montserrat", "dejavusans", sans-serif;
  font-size: 10.9pt;
  color: {$T['text']};
  line-height: 1.55;
}

/* ---------- Titulní strana (barevný blok přes celou stranu) ---------- */
.cover { page-break-after: always; }
.cover-band {
  background: {$T['cover_bg']};
  color: #ffffff;
  padding: 18mm 16mm 14mm 16mm;
  height: 250mm;
}
.cover-rule { border-top: 4px solid {$T['cover_rule']}; margin-bottom: 12mm; width: 100%; }
.cover-logo { margin-bottom: 12mm; }
.logo-mark {
  display: inline-block; background: #ffffff; color: {$T['cover_bg']};
  font-weight: 700; font-size: 22pt; line-height: 1;
  padding: 4mm 4.6mm; border-radius: 3mm;
}
.cover-eyebrow {
  font-size: 10pt; letter-spacing: 4px; text-transform: uppercase;
  color: {$T['cover_eyebrow']}; margin-bottom: 7mm;
}
.cover-title {
  font-size: 29pt; font-weight: 700; line-height: 1.14;
  color: #ffffff; margin: 0 0 9mm 0; padding: 0; border: none;
}
.cover-purpose { font-size: 12pt; color: {$T['cover_purpose']}; line-height: 1.5; margin-bottom: 16mm; }
/* bold/code na barevném podkladu musí být bílé (globální strong má barvu tématu) */
.cover-band strong { color: #ffffff; }
.cover-band code { background: transparent; border: none; color: #ffffff; padding: 0; }
.cover-meta { font-size: 9.5pt; color: {$T['cover_purpose']}; width: 100%; border-collapse: collapse; }
.cover-meta td { padding: 6pt 0; border-top: 0.5pt solid {$T['cover_meta_border']}; vertical-align: middle; }
.cover-meta tr.last td { border-bottom: 0.5pt solid {$T['cover_meta_border']}; }
.cover-meta-label {
  width: 44mm; color: {$T['cover_meta_label']}; letter-spacing: 2px; text-transform: uppercase;
  font-size: 8.2pt; font-weight: 700;
}
.cover-meta-value { padding-left: 6mm; color: {$T['cover_meta_value']}; }

/* ---------- Obsah (TOC) ---------- */
.toc { page-break-after: always; }
.toc-title {
  color: {$T['primary']}; font-size: 21pt; font-weight: 700;
  margin: 6mm 0 7mm 0; padding-bottom: 3mm; border-bottom: 2px solid {$T['heading_rule']};
}
.toc-h2 { margin: 2.6mm 0; font-size: 11pt; }
.toc-h2 a { color: {$T['text']}; text-decoration: none; }
.toc-num { color: {$T['accent']}; font-weight: 700; }

/* ---------- Nadpisy ---------- */
h1, h2, h3, h4, h5, h6 {
  color: {$T['primary']}; font-weight: 700; line-height: 1.25; page-break-after: avoid;
}
h1 {
  font-size: 20pt; margin: 7mm 0 4.5mm 0; padding-bottom: 2.5mm;
  border-bottom: 2px solid {$T['heading_rule']};
}
h1.pb, h2.pb { page-break-before: always; }
div.pb { page-break-before: always; break-before: page; height: 0; margin: 0; padding: 0; }
h2 {
  font-size: 15pt; margin: 8mm 0 3mm 0; padding-bottom: 1.5mm;
  border-bottom: 0.6pt solid {$T['border']};
}
h3 { font-size: 12.6pt; margin: 6mm 0 2.2mm 0; color: {$T['primary_dark']}; }
h4 { font-size: 11.3pt; margin: 4.5mm 0 1.8mm 0; color: {$T['primary_mid']}; }
h5, h6 { font-size: 10.9pt; margin: 4mm 0 1.5mm 0; color: {$T['primary_mid']}; }

/* ---------- Text ---------- */
p { margin: 0 0 2.8mm 0; text-align: justify; }
ul, ol { margin: 1mm 0 3.2mm 0; padding-left: 6mm; }
li { margin-bottom: 1.4mm; line-height: 1.5; }
li.task { list-style: none; margin-left: -4mm; }
li.task .cb { color: {$T['primary_dark']}; font-size: 11.5pt; }

strong { color: {$T['primary']}; }
em { font-style: italic; }
del { text-decoration: line-through; color: {$T['muted']}; }
sup.fnref { font-size: 7pt; vertical-align: super; line-height: 0; }
sup.fnref a { color: {$T['accent']}; text-decoration: none; font-weight: 700; }

code {
  font-family: "jetbrainsmono", monospace; font-size: 9.2pt;
  background: {$T['surface']}; border: 0.4pt solid {$T['surface_border']}; border-radius: 2pt;
  padding: 0 3pt; color: {$T['primary_dark']};
}

a { color: {$T['link']}; text-decoration: underline; }
.xref { color: {$T['primary_dark']}; font-style: italic; }

/* ---------- Callout / blockquote ---------- */
.callout {
  margin: 3.5mm 0; padding: 3mm 5mm 1.5mm 5mm;
  background: {$T['callout_bg']}; border-left: 3pt solid {$T['callout_border']}; border-radius: 2pt;
  page-break-inside: avoid;
}
.callout p { margin: 0 0 2mm 0; }
.callout ul, .callout ol { margin: 1mm 0 2mm 0; }
.callout h3, .callout h4 { margin: 0 0 2mm 0; color: {$T['primary']}; }
.callout-warn { background: {$T['warn_bg']}; border-left-color: {$T['warn_border']}; }
.callout-warn strong { color: {$T['warn_fg']}; }

hr { border: none; border-top: 0.6pt solid {$T['border']}; margin: 5mm 0; }

/* ---------- Tabulky ---------- */
table.md-tab {
  border-collapse: collapse; width: 100%; margin: 2.5mm 0 4.2mm 0;
  table-layout: fixed;                 /* nedovol buňce roztáhnout tabulku přes stránku */
  font-size: {$tf}pt; line-height: 1.35;
  overflow-wrap: break-word; word-wrap: break-word; word-break: break-word;
}
table.md-tab th {
  background: {$T['primary']}; color: #ffffff; font-weight: 700;
  padding: 1.8mm 2.4mm; border: 0.4pt solid {$T['primary']}; text-align: left;
}
/* tučný text v hlavičce tabulky musí zůstat čitelný (jinak barevný strong na
   stejně barevném pozadí = neviditelný); zděď bílou barvu z th. */
table.md-tab th strong, table.md-tab th b { color: #ffffff; }
table.md-tab td {
  padding: 1.6mm 2.4mm; border: 0.4pt solid {$T['border']}; vertical-align: top;
  overflow-wrap: break-word; word-wrap: break-word;
}
table.md-tab tr:nth-child(even) td { background: {$T['table_zebra']}; }

/* ---------- Obrázky ---------- */
.fig { margin: 3mm 0 4mm 0; page-break-inside: avoid; text-align: center; }
.fig img {
  max-width: 100%; border: 0.6pt solid {$T['border']}; border-radius: 2pt;
  padding: 2mm; background: #fff;
}
.fig-caption { margin-top: 1.5mm; font-size: 8.8pt; color: {$T['muted']}; font-style: italic; }
/* popisek pod obrázkem zapsaný jako samostatný *kurzívový* řádek za obrázkem */
.fig-cap { text-align: center; margin: -1mm 0 4.5mm 0; color: {$T['muted']}; font-size: 9.2pt; }

/* ---------- Fenced code / ASCII diagramy (tmavé, vzdušné) ---------- */
pre.code-block {
  background: {$T['code_bg']}; color: {$T['code_fg']};
  border-radius: 3pt;
  padding: 3.2mm 4mm; margin: 2.8mm 0 4mm 0;
  font-family: "jetbrainsmono", monospace; font-size: {$cf}pt;
  line-height: 1.55; page-break-inside: avoid;
  white-space: pre-wrap; overflow-wrap: break-word;
}
pre.code-block code {
  background: transparent; border: none; padding: 0; color: inherit;
  font-family: inherit; font-size: inherit;
}

/* ---------- Glyph náhrady ---------- */
.g-warn { font-family: "dejavusans", sans-serif; }
.g-ok  { color: {$T['ok']}; font-weight: 700; }
.g-no  { color: {$T['no']}; font-weight: 700; }
.g-ph2 { color: {$T['amber2']}; }
.g-ph3 { color: {$T['info2']}; }
.lbl   { color: {$T['primary_dark']}; }

/* Barevné stavové puntíky (🟢🟡🔴⚪…) */
.g-dot { font-size: 0.9em; line-height: 1; }
.g-dot-green { color: {$T['ok']}; }
.g-dot-amber { color: {$T['amber']}; }
.g-dot-red   { color: {$T['no']}; }
.g-dot-blue  { color: {$T['info']}; }
.g-dot-gray  { color: {$T['gray']}; }

/* ---------- Poznámky pod čarou ---------- */
hr.fn-sep { border: none; border-top: 0.6pt solid {$T['border']}; margin: 7mm 0 3mm 0; }
.footnotes { font-size: 9pt; color: {$T['muted2']}; line-height: 1.45; }
.footnotes ol { padding-left: 6mm; margin: 0; }
.footnotes li { margin-bottom: 1.2mm; }
.fn-back { text-decoration: none; color: {$T['link']}; }
CSS;
}

// =====================================================================
//  Mermaid → PNG přes mermaid-cli (mmdc)
//  ```mermaid bloky se vyrenderují do PNG a v markdownu se nahradí obrázkem
//  ![](png). Když mmdc chybí nebo render selže, blok se PONECHÁ (spadne do
//  code-boxu) — graceful degradation. PNG se cachují dle hashe obsahu.
// =====================================================================
// ---------------------------------------------------------------------
//  Velikost písma v code blocích.
//  DEFAULT: NEzmenšovat — vrať 9pt a dlouhé řádky nech zalomit
//  (pre.code-block má white-space: pre-wrap). Platí pro oba renderery.
//  Volitelně přes config:
//    'code_font_pt' => 9.0    // pevná velikost (přebije vše)
//    'code_autofit' => true   // staré chování: zmenšit, aby se řádek vešel
// ---------------------------------------------------------------------
function computeCodeFontPt(int $maxCodeWidth): float
{
    global $CFG;
    if (isset($CFG['code_font_pt']) && $CFG['code_font_pt'] !== null) {
        return (float) $CFG['code_font_pt'];
    }
    if (empty($CFG['code_autofit'])) {
        return 9.0;                       // default: bez zdrobňování → zalomení
    }
    if ($maxCodeWidth <= 0) {
        return 9.0;
    }
    // Auto-fit JEN na vyžádání: zmenši písmo, aby se nejširší řádek vešel.
    // 0.62 = kalibrovaný advance JetBrains Mono vč. paddingu (stejná ~0.6em mono
    // šířka jako dřívější Cascadia; 0.59 podhodnocoval a řádek se zalamoval).
    $pt = (168.0 * 72.0) / (25.4 * 0.62 * $maxCodeWidth);
    return max(6.8, min(9.0, $pt));
}

function locateMmdc(): ?string
{
    global $CFG, $TOOLS_DIR;
    $cfgPath = $CFG['mermaid']['mmdc'] ?? null;
    if ($cfgPath && is_file($cfgPath)) { return $cfgPath; }

    $bin   = (DIRECTORY_SEPARATOR === '\\') ? 'mmdc.cmd' : 'mmdc';
    $local = $TOOLS_DIR . DIRECTORY_SEPARATOR . 'node_modules' . DIRECTORY_SEPARATOR
           . '.bin' . DIRECTORY_SEPARATOR . $bin;
    if (is_file($local)) { return $local; }

    // na PATH
    $finder = (DIRECTORY_SEPARATOR === '\\') ? 'where mmdc 2>NUL' : 'command -v mmdc 2>/dev/null';
    $out = @shell_exec($finder);
    if ($out) {
        $line = trim(strtok($out, "\n"));
        if ($line !== '' && is_file($line)) { return $line; }
    }
    return null;
}

// Vytvoř runtime puppeteer config (args + executablePath). Prohlížeč hledá
// v engine-local `.puppeteer` (chrome-headless-shell / chrome). Předáním
// executablePath se obejde resolveExecutablePath („Could not find Chrome").
function mermaidPuppeteerConfig(): ?string
{
    global $CFG, $TOOLS_DIR;
    $exe = $CFG['mermaid']['chrome'] ?? (getenv('MD2PDF_CHROME') ?: null);
    // 1) prohlížeč stažený puppeteerem v engine-local .puppeteer
    if (!$exe) {
        $base = str_replace('\\', '/', $TOOLS_DIR) . '/.puppeteer';
        foreach (['chrome-headless-shell', 'chrome'] as $kind) {
            $leaf = ($kind === 'chrome') ? 'chrome.exe' : $kind . '.exe';
            // Windows: .puppeteer/<kind>/<platform-ver>/<kind>-<platform>/<leaf>
            $hits = glob("$base/$kind/*/$kind-*/$leaf");
            // unix: .../<kind>/<platform-ver>/<...>/<kind>
            if (!$hits) { $hits = glob("$base/$kind/*/*/$kind"); }
            if ($hits) { $exe = $hits[0]; break; }
        }
    }
    // 2) systémový Chrome / Edge (AV-friendly, bez stahování)
    if (!$exe) {
        $sys = [
            'C:/Program Files/Google/Chrome/Application/chrome.exe',
            'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe',
            'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
            'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
            '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser',
            '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
        ];
        foreach ($sys as $p) { if (is_file($p)) { $exe = $p; break; } }
    }
    $conf = ['args' => ['--no-sandbox', '--disable-gpu']];
    if ($exe && is_file($exe)) { $conf['executablePath'] = str_replace('\\', '/', $exe); }

    $cacheDir = $TOOLS_DIR . DIRECTORY_SEPARATOR . '.mermaid-cache';
    @mkdir($cacheDir, 0775, true);
    $path = $cacheDir . DIRECTORY_SEPARATOR . 'puppeteer-runtime.json';
    if (@file_put_contents($path, json_encode($conf, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
        return null;
    }
    return $path;
}

function renderMermaidToPng(string $src, string $mmdc): ?string
{
    global $CFG, $TOOLS_DIR;
    $src   = configTextReplaceMermaid($src);   // normalizace i v popiscích diagramů
    $theme = (string) ($CFG['mermaid']['theme'] ?? 'default');
    $bg    = (string) ($CFG['mermaid']['background'] ?? 'white');
    $scale = (string) ($CFG['mermaid']['scale'] ?? 2.5);

    $cacheDir = $TOOLS_DIR . DIRECTORY_SEPARATOR . '.mermaid-cache';
    @mkdir($cacheDir, 0775, true);
    $key = sha1($src . "|{$theme}|{$bg}|{$scale}");
    $png = $cacheDir . DIRECTORY_SEPARATOR . $key . '.png';
    if (is_file($png) && filesize($png) > 0) {
        return str_replace('\\', '/', $png);  // cache hit
    }

    $mmd = $cacheDir . DIRECTORY_SEPARATOR . $key . '.mmd';
    file_put_contents($mmd, $src);

    // engine-local puppeteer cache (self-contained, gitignored) — ať mmdc najde prohlížeč
    $pCache = $TOOLS_DIR . DIRECTORY_SEPARATOR . '.puppeteer';
    if (is_dir($pCache)) { putenv('PUPPETEER_CACHE_DIR=' . $pCache); }

    $args = [$mmdc, '-i', $mmd, '-o', $png, '-t', $theme, '-b', $bg, '-s', $scale];
    $pptr = mermaidPuppeteerConfig();
    if ($pptr !== null) { $args[] = '-p'; $args[] = $pptr; }

    $cmd = implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
    @exec($cmd, $o, $rc);

    if ($rc === 0 && is_file($png) && filesize($png) > 0) {
        return str_replace('\\', '/', $png);
    }
    warnMermaidFailed($o);
    return null;
}

// Selhaný diagram degraduje na code block — bez hlášky je to tichá ztráta
// obsahu (typicky když 'text_replace_mermaid' rozbije syntaxi).
function warnMermaidFailed(array $out): void
{
    $msg = trim(implode(' ', array_slice($out, 0, 3)));
    fwrite(STDERR, "  (mermaid: diagram se nevykreslil → ponechán jako code block"
        . ($msg !== '' ? '; ' . mb_strimwidth($msg, 0, 160, '…') : '') . ")\n");
}

function preprocessMermaid(string $md): string
{
    global $CFG;
    if (($CFG['mermaid']['enabled'] ?? true) === false) { return $md; }
    if (strpos($md, 'mermaid') === false) { return $md; }

    static $mmdc = null;
    static $warned = false;
    if ($mmdc === null) { $mmdc = locateMmdc() ?? ''; }
    if ($mmdc === '') {
        if (!$warned) {
            fwrite(STDERR, "  (mermaid: mmdc nenalezen — bloky ponechány jako kód; spusť `npm install` v enginu)\n");
            $warned = true;
        }
        return $md;
    }

    // atributy z info-stringu (height=…) se u PNG cesty ignorují — sazbu řídí mPDF
    return preg_replace_callback(
        MERMAID_FENCE_RE,
        function ($m) use ($mmdc) {
            $png = renderMermaidToPng($m[2], $mmdc);
            return $png === null ? $m[0] : '![](' . $png . ')';
        },
        $md
    );
}

// =====================================================================
//  CHROME RENDERER (default) — HTML → PDF přes headless Chrome (puppeteer)
//  + GhostScript (spojení titulky+těla a optimalizace). Vektorový mermaid
//  (SVG, ne PNG), full-bleed titulka bez furniture, běžící hlavička/patička
//  + čísla stran. Mezivýstupy jdou do temp; do output_dir se zapíše jen
//  finální {base}.pdf. Vyžaduje Node (render-pdf.mjs + puppeteer) a GhostScript.
// =====================================================================
function chromeExe(): ?string
{
    global $CFG;
    $cfg = $CFG['chrome']['exe'] ?? (getenv('MD2PDF_CHROME') ?: null);
    if ($cfg && is_file($cfg)) { return str_replace('\\', '/', $cfg); }
    foreach ([
        'C:/Program Files/Google/Chrome/Application/chrome.exe',
        'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe',
        'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
        'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
        '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser',
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    ] as $p) {
        if (is_file($p)) { return str_replace('\\', '/', $p); }
    }
    return null;
}

function ghostscriptExe(): ?string
{
    global $CFG;
    $cfg = $CFG['chrome']['gs'] ?? null;
    if ($cfg && is_file($cfg)) { return $cfg; }
    $cands = (DIRECTORY_SEPARATOR === '\\')
        ? ['c:/inetpub/GhostScript/bin/gswin64c.exe']
        : ['/usr/bin/gs', '/usr/local/bin/gs'];
    foreach ($cands as $c) { if (is_file($c)) { return $c; } }
    $finder = (DIRECTORY_SEPARATOR === '\\') ? 'where gswin64c 2>NUL' : 'command -v gs 2>/dev/null';
    $out = @shell_exec($finder);
    if ($out) { $l = trim(strtok($out, "\n")); if ($l !== '' && is_file($l)) { return $l; } }
    return null;
}

// mermaid → vektorové SVG (obdoba renderMermaidToPng, ale -o .svg; cache dle hashe)
function renderMermaidToSvg(string $src, string $mmdc): ?string
{
    global $CFG, $TOOLS_DIR;
    $src   = configTextReplaceMermaid($src);   // normalizace i v popiscích diagramů
    $theme = (string) ($CFG['mermaid']['theme'] ?? 'default');
    $bg    = (string) ($CFG['mermaid']['background'] ?? 'white');
    $cacheDir = $TOOLS_DIR . DIRECTORY_SEPARATOR . '.mermaid-cache';
    @mkdir($cacheDir, 0775, true);
    $key = sha1('svg|' . $src . "|{$theme}|{$bg}");
    $svgPath = $cacheDir . DIRECTORY_SEPARATOR . $key . '.svg';
    if (is_file($svgPath) && filesize($svgPath) > 0) { return $svgPath; }
    $mmd = $cacheDir . DIRECTORY_SEPARATOR . $key . '.mmd';
    file_put_contents($mmd, $src);
    $pCache = $TOOLS_DIR . DIRECTORY_SEPARATOR . '.puppeteer';
    if (is_dir($pCache)) { putenv('PUPPETEER_CACHE_DIR=' . $pCache); }
    $args = [$mmdc, '-i', $mmd, '-o', $svgPath, '-t', $theme, '-b', $bg];
    $pptr = mermaidPuppeteerConfig();
    if ($pptr !== null) { $args[] = '-p'; $args[] = $pptr; }
    $cmd = implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
    @exec($cmd, $o, $rc);
    if ($rc === 0 && is_file($svgPath) && filesize($svgPath) > 0) { return $svgPath; }
    warnMermaidFailed($o);
    return null;
}

// fence s volitelnými atributy v info-stringu: ```mermaid height=120mm
// (skupina 1 = atributy nebo '', skupina 2 = zdroj diagramu)
const MERMAID_FENCE_RE = '/^[ \t]*`{3,}[ \t]*mermaid([ \t][^\r\n]*)?\r?\n(.*?)\r?\n[ \t]*`{3,}[ \t]*$/ms';

// délka v mm z configu/atributu ('245mm', '24.5cm', 245) → float mm
function mmValue($v, float $default): float
{
    if (is_numeric($v)) { return (float) $v; }
    if (is_string($v) && preg_match('/([\d.]+)\s*(mm|cm)?/i', $v, $m)) {
        $n = (float) $m[1];
        return (isset($m[2]) && strtolower($m[2]) === 'cm') ? $n * 10 : $n;
    }
    return $default;
}

// výška z info-stringu fence → mm; null = neuvedeno. Jednotky: mm (default),
// cm, nebo % použitelné výšky strany (```mermaid height=50%).
function mermaidFenceHeight(?string $info): ?float
{
    if ($info !== null && preg_match('/\bheight\s*=\s*"?([\d.]+)\s*(mm|cm|%)?"?/i', $info, $m)) {
        $n = (float) $m[1];
        $u = isset($m[2]) ? strtolower($m[2]) : 'mm';
        if ($u === '%')  { return contentHeightMm() * $n / 100.0; }
        if ($u === 'cm') { return $n * 10; }
        return $n;
    }
    return null;
}

// šířka tiskového sloupce v mm (A4 − levý/pravý okraj chrome rendereru)
function contentWidthMm(): float
{
    global $CFG;
    $m = $CFG['chrome']['margins'] ?? [];
    return 210.0 - mmValue($m['left'] ?? null, 18.0) - mmValue($m['right'] ?? null, 18.0);
}

// použitelná výška strany v mm (A4 − horní/dolní okraj chrome rendereru)
function contentHeightMm(): float
{
    global $CFG;
    $m = $CFG['chrome']['margins'] ?? [];
    return 297.0 - mmValue($m['top'] ?? null, 22.0) - mmValue($m['bottom'] ?? null, 16.0);
}

// neutralizuj fixní rozměry SVG → škáluje se na šířku sloupce. Diagram, který
// by při width:100% přesáhl použitelnou výšku strany (mermaid.max_height,
// default 245mm), se zmenší na fit — Chrome SVG přes zlom neumí a ořízl by ho.
// $heightMm = per-diagram strop z fence (```mermaid height=120mm / height=50%);
// je to MAXIMUM — menší diagram se nezvětšuje.
function responsiveSvg(string $svg, ?float $heightMm = null): string
{
    global $CFG;
    $svg = preg_replace('/^\xEF\xBB\xBF/', '', $svg);
    $svg = preg_replace('/<\?xml.*?\?>/s', '', $svg);
    $svg = preg_replace('/<!DOCTYPE.*?>/s', '', $svg);
    if (preg_match('/<svg\b[^>]*\bviewBox="\s*[-\d.]+[\s,]+[-\d.]+[\s,]+([\d.]+)[\s,]+([\d.]+)\s*"/i', $svg, $vb)) {
        $style = 'width:100%;height:auto;display:block;margin:0 auto';
        $vbW = (float) $vb[1];
        $vbH = (float) $vb[2];
        if ($vbW > 0 && $vbH > 0) {
            $cap  = mmValue($CFG['mermaid']['max_height'] ?? null, 245.0);
            if ($heightMm !== null) { $cap = min($heightMm, $cap); }
            $colW = contentWidthMm();
            $natH = $colW * $vbH / $vbW;  // výška při roztažení na šířku sloupce
            if ($natH > $cap) {
                $w = $cap * $vbW / $vbH;
                $style = sprintf('height:%.1fmm;width:%.1fmm;max-width:100%%;display:block;margin:0 auto', $cap, $w);
            }
        }
        $svg = preg_replace('/(<svg\b[^>]*?)\s+width="[^"]*"/i',  '$1', $svg, 1);
        $svg = preg_replace('/(<svg\b[^>]*?)\s+height="[^"]*"/i', '$1', $svg, 1);
        $svg = preg_replace('/(<svg\b[^>]*?)\s+style="[^"]*"/i',  '$1', $svg, 1);
        $svg = preg_replace('/<svg\b/i', '<svg style="' . $style . '"', $svg, 1);
    }
    return $svg;
}

// počet stran PDF přes GhostScript (starý PDF interpret kvůli runpdfbegin)
function gsPageCount(string $gs, string $pdf): int
{
    $ps  = '(' . str_replace('\\', '/', $pdf) . ') (r) file runpdfbegin pdfpagecount = quit';
    $cmd = implode(' ', array_map('escapeshellarg', [$gs, '-q', '-dNODISPLAY', '-dNEWPDF=false', '-dNOSAFER', '-c', $ps])) . ' 2>&1';
    @exec($cmd, $o, $rc);
    foreach ($o as $l) { if (preg_match('/^\d+$/', trim($l))) { return (int) trim($l); } }
    return 0;
}

function renderDocumentChrome(string $mdPath): array
{
    global $OUT_DIR, $OUT_SUFFIX, $SRC_DIR, $AUTHOR, $COMPANY, $BRAND, $CFG, $TOOLS_DIR;

    $chrome = chromeExe();
    $gs     = ghostscriptExe();
    if ($chrome === null) { throw new RuntimeException("Chrome/Edge nenalezen (nastav 'chrome'=>['exe'=>…] nebo env MD2PDF_CHROME; případně 'renderer'=>'mpdf')"); }
    if ($gs === null)     { throw new RuntimeException("GhostScript nenalezen (nastav 'chrome'=>['gs'=>…]; případně 'renderer'=>'mpdf')"); }

    $base = pathinfo($mdPath, PATHINFO_FILENAME);
    $md   = file_get_contents($mdPath);
    if ($md === false) { throw new RuntimeException("Nelze číst {$mdPath}"); }
    $md = str_replace("\xEF\xBB\xBF", '', $md);

    $meta  = parseMeta($md);
    $split = splitTitle($md);
    $title = configTextReplaceText($split['title']);   // titulka/hlavička/metadata stejně jako tělo

    // poznámky pod čarou: vyřízni definice, očísluj reference (před parserem)
    $fn = preprocessFootnotes($split['body']);
    $GLOBALS['FN_ORDER'] = $fn['order'];

    // mermaid → vektorové SVG (placeholder ![](mermaidsvg:N), pak inline)
    $svgStore = [];
    $body = $fn['body'];
    if (($CFG['mermaid']['enabled'] ?? true) !== false && strpos($body, 'mermaid') !== false) {
        $mmdc = locateMmdc();
        if ($mmdc) {
            $body = preg_replace_callback(
                MERMAID_FENCE_RE,
                function ($m) use (&$svgStore, $mmdc) {
                    $svg = renderMermaidToSvg($m[2], $mmdc);
                    if ($svg === null) { return $m[0]; }
                    $i = count($svgStore);
                    $svgStore[$i] = ['svg' => $svg, 'h' => mermaidFenceHeight($m[1])];
                    return '![](mermaidsvg:' . $i . ')';
                },
                $body
            );
        }
    }

    $parsed       = mdToHtml($body);
    $bodyHtml     = applyGlyphSubstitutions($parsed['html']);
    $toc          = $parsed['toc'];
    $maxCodeWidth = $parsed['maxCodeWidth'];

    $bodyHtml = preg_replace_callback('/<img\s+src="mermaidsvg:(\d+)"[^>]*>/i',
        function ($m) use ($svgStore) {
            $i = (int) $m[1];
            if (!isset($svgStore[$i])) { return ''; }
            return responsiveSvg(file_get_contents($svgStore[$i]['svg']), $svgStore[$i]['h']);
        }, $bodyHtml);
    $bodyHtml = str_replace('<!--/fig-->', '', $bodyHtml);
    $bodyHtml = preg_replace('~<hr\s*/?>\s*(?=<h[12]\b)~', '', $bodyHtml);
    $bodyHtml = preg_replace('~<hr\s*/?>\s*$~', '', $bodyHtml);
    $bodyHtml .= renderFootnotesHtml($fn['order'], $fn['defs']);

    $codeFontPt = computeCodeFontPt($maxCodeWidth);
    $css = buildCss(8.9, $codeFontPt);

    // ---- titulní strana + TOC (HTML fragment) ----
    $genDate = date($CFG['date_format'] ?? 'j. n. Y');
    $purpose = $meta['purpose'] ? '<div class="cover-purpose">' . mdInline($meta['purpose']) . '</div>' : '';
    $purpose = applyGlyphSubstitutions($purpose);
    $MS   = $CFG['strings']['meta'] ?? [];
    $rows = [];
    $rows[] = [$MS['document'] ?? 'Dokument', htmlspecialchars($base, ENT_QUOTES, 'UTF-8') . '.md'];
    if ($meta['version']) { $rows[] = [$MS['version'] ?? 'Verze', mdInline($meta['version'])]; }
    if ($meta['date'])    { $rows[] = [$MS['date'] ?? 'Datum', htmlspecialchars($meta['date'], ENT_QUOTES, 'UTF-8')]; }
    if ($AUTHOR !== '')   { $rows[] = [$MS['author'] ?? 'Autor', htmlspecialchars($AUTHOR, ENT_QUOTES, 'UTF-8')]; }
    if ($COMPANY !== '')  { $rows[] = [$MS['company'] ?? 'Společnost', htmlspecialchars($COMPANY, ENT_QUOTES, 'UTF-8')]; }
    $rows[] = [$MS['generated'] ?? 'Vygenerováno', $genDate];
    $metaRows = '';
    $lastIdx  = count($rows) - 1;
    foreach ($rows as $i => $r) {
        $trCls = ($i === $lastIdx) ? ' class="last"' : '';
        $metaRows .= '<tr' . $trCls . '><td class="cover-meta-label">'
                  . htmlspecialchars($r[0], ENT_QUOTES, 'UTF-8') . '</td>'
                  . '<td class="cover-meta-value">' . $r[1] . '</td></tr>';
    }
    $metaRows = configTextReplaceHtml($metaRows);
    $dkRaw   = (string) ($CFG['doc_kind'] ?? '');
    $dk      = htmlspecialchars($dkRaw, ENT_QUOTES, 'UTF-8');
    $eyebrow = $BRAND !== ''
        ? ($dk !== '' ? $dk . ' &#183; ' : '') . htmlspecialchars($BRAND, ENT_QUOTES, 'UTF-8')
        : $dk;
    $logoSvg = $CFG['logo']['svg'] ?? null;
    $logoPng = $CFG['logo']['png'] ?? null;
    if ($logoSvg === null && $logoPng === null) {
        $logoSvg = $TOOLS_DIR . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'logo-clean.svg';
        $logoPng = $TOOLS_DIR . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'logo-white.png';
    }
    $logoFile = ($logoSvg && is_file($logoSvg)) ? $logoSvg : (($logoPng && is_file($logoPng)) ? $logoPng : null);
    $logoHtml = '';
    if ($logoFile !== null) {
        $logoUrl  = 'file:///' . str_replace('\\', '/', $logoFile);
        $logoHtml = '<div class="cover-logo-bottom"><img src="' . htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8') . '" alt="" /></div>';
    }
    $cover = <<<HTML
<div class="cover">
  <div class="cover-band">
    <div class="cover-rule"></div>
    <div class="cover-eyebrow">{$eyebrow}</div>
    <h1 class="cover-title">{$title}</h1>
    {$purpose}
    <table class="cover-meta" cellspacing="0" cellpadding="0">
      {$metaRows}
    </table>
    {$logoHtml}
  </div>
</div>
HTML;

    $tocH2   = array_values(array_filter($toc, fn ($t) => $t['level'] === 2));
    $tocHtml = '';
    if (count($tocH2) >= 4) {
        $tocTitle = htmlspecialchars($CFG['strings']['toc_title'] ?? 'Obsah', ENT_QUOTES, 'UTF-8');
        $tocHtml = '<div class="toc"><div class="toc-title">' . $tocTitle . '</div>' . "\n";
        foreach ($tocH2 as $t) {
            $txt = applyGlyphSubstitutions(mdInline($t['text']));
            $tocHtml .= '<div class="toc-h2"><a href="#' . $t['slug'] . '">' . $txt . "</a></div>\n";
        }
        $tocHtml .= "</div>\n";
    }

    // ---- CSS pro Chrome: full-bleed titulka, okraje těla řídí puppeteer ----
    $fontsDir = str_replace('\\', '/', $TOOLS_DIR) . '/fonts';
    $fontFace = '@font-face{font-family:"montserrat";src:url("file:///' . $fontsDir . '/Montserrat-Regular.ttf");font-weight:normal;font-style:normal;font-display:block;}'
        . '@font-face{font-family:"montserrat";src:url("file:///' . $fontsDir . '/Montserrat-Bold.ttf");font-weight:bold;font-style:normal;font-display:block;}'
        . '@font-face{font-family:"montserrat";src:url("file:///' . $fontsDir . '/Montserrat-Italic.ttf");font-weight:normal;font-style:italic;font-display:block;}'
        . '@font-face{font-family:"montserrat";src:url("file:///' . $fontsDir . '/Montserrat-BoldItalic.ttf");font-weight:bold;font-style:italic;font-display:block;}'
        . '@font-face{font-family:"jetbrainsmono";src:url("file:///' . $fontsDir . '/JetBrainsMono-Regular.ttf");font-weight:normal;font-display:block;}'
        . '@font-face{font-family:"jetbrainsmono";src:url("file:///' . $fontsDir . '/JetBrainsMono-Bold.ttf");font-weight:bold;font-display:block;}'
        . '*{ -webkit-print-color-adjust:exact !important; print-color-adjust:exact !important; }';
    $coverCss = '@page{ size:A4; margin:0; }'
        // Bleed: band i body mírně přes okraj (overflow:hidden ořízne) — Chrome
        // při margin:0 občas nechá sub-pixel proužek vpravo; přesah ho přebije.
        . 'html,body{ margin:0; padding:0; width:101%; height:297mm; overflow:hidden; background:' . tc('cover_bg') . '; }'
        . '.cover{ page-break-after:auto; }'
        . '.cover-band{ box-sizing:border-box; width:101%; height:297mm; display:flex; flex-direction:column; }'
        . '.cover-logo-bottom{ margin-top:auto; text-align:center; padding-top:8mm; }'
        . '.cover-logo-bottom img{ width:42mm; }';
    $mainCss = '@page{ size:A4; }'
        . 'html,body{ margin:0; padding:0; }'
        . '.toc{ page-break-after:always; }'
        . '.toc-title{ margin-top:0; }'
        . '.fig svg{ max-width:100%; height:auto; }'
        . '.fig img{ box-sizing:border-box; max-width:100%; }'
        // nadpisy začínající čerstvou stranu (zlom .pb, první za obsahem,
        // nebo úplně první v těle) → bez horního marginu, ať sedí konzistentně
        . 'h1.pb, h2.pb, div.pb + h1, div.pb + h2,'
        . '.toc + h1, .toc + h2,'
        . 'body > h1:first-child, body > h2:first-child{ margin-top:0; padding-top:0; }';
    $mkDoc = function (string $extraCss, string $inner) use ($css, $fontFace): string {
        return "<!DOCTYPE html>\n<html lang=\"cs\"><head><meta charset=\"utf-8\">\n<style>\n"
            . $css . "\n" . $fontFace . "\n" . $extraCss . "\n</style>\n</head>\n<body>\n"
            . $inner . "\n</body></html>\n";
    };

    // ---- temp pracovní adresář (mezivýstupy se po sobě uklidí) ----
    $work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'md2pdf-chrome-' . getmypid() . '-' . substr(sha1($mdPath), 0, 8);
    @mkdir($work, 0775, true);
    $coverHtml = $work . DIRECTORY_SEPARATOR . 'cover.html';
    $mainHtml  = $work . DIRECTORY_SEPARATOR . 'main.html';
    $coverPdf  = $work . DIRECTORY_SEPARATOR . 'cover.pdf';
    $mainPdf   = $work . DIRECTORY_SEPARATOR . 'main.pdf';
    $coverJob  = $work . DIRECTORY_SEPARATOR . 'cover-job.json';
    $mainJob   = $work . DIRECTORY_SEPARATOR . 'main-job.json';
    $tmpFinal  = $work . DIRECTORY_SEPARATOR . 'final.pdf';
    file_put_contents($coverHtml, $mkDoc($coverCss, $cover));
    file_put_contents($mainHtml,  $mkDoc($mainCss, $tocHtml . "\n" . $bodyHtml));

    // ---- header/footer šablony pro tělo (systémový font — izolovaný kontext) ----
    $pageLabel = htmlspecialchars($CFG['strings']['page_label'] ?? 'Strana', ENT_QUOTES, 'UTF-8');
    $hBrand = htmlspecialchars($BRAND, ENT_QUOTES, 'UTF-8');
    $hTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $hComp  = htmlspecialchars($COMPANY, ENT_QUOTES, 'UTF-8');
    $footKind  = $dkRaw !== '' ? mb_strtolower($dkRaw, 'UTF-8') : '';
    $footRight = ($footKind !== '' ? htmlspecialchars($footKind, ENT_QUOTES, 'UTF-8') . ' &#183; ' : '') . $genDate;
    $headerTpl = '<div style="font-family:Arial,sans-serif;font-size:8pt;color:' . tc('muted') . ';width:100%;padding:0 18mm;box-sizing:border-box;">'
        . '<table style="width:100%;border-collapse:collapse;border-bottom:0.5pt solid ' . tc('border') . ';"><tr>'
        . '<td style="text-align:left;padding-bottom:1mm;"><span style="color:' . tc('primary') . ';font-weight:bold;">' . $hBrand . '</span>'
        . ($hBrand !== '' ? ' &#183; ' : '') . $hTitle . '</td>'
        . '<td style="text-align:right;color:' . tc('primary') . ';font-weight:bold;padding-bottom:1mm;width:40mm;">' . $hComp . '</td>'
        . '</tr></table></div>';
    $footerTpl = '<div style="font-family:Arial,sans-serif;font-size:8pt;color:' . tc('muted') . ';width:100%;padding:0 18mm;box-sizing:border-box;">'
        . '<table style="width:100%;border-collapse:collapse;border-top:0.5pt solid ' . tc('border') . ';"><tr>'
        . '<td style="text-align:left;color:' . tc('primary') . ';font-weight:bold;padding-top:1mm;">' . $hComp . '</td>'
        . '<td style="text-align:center;padding-top:1mm;">' . $pageLabel . ' <span class="pageNumber"></span> / <span class="totalPages"></span></td>'
        . '<td style="text-align:right;padding-top:1mm;">' . $footRight . '</td>'
        . '</tr></table></div>';

    $margins = $CFG['chrome']['margins'] ?? ['top' => '22mm', 'bottom' => '16mm', 'left' => '18mm', 'right' => '18mm'];
    file_put_contents($coverJob, json_encode([
        'html' => str_replace('\\', '/', $coverHtml), 'out' => str_replace('\\', '/', $coverPdf),
        'chrome' => $chrome, 'margin' => ['top' => '0', 'bottom' => '0', 'left' => '0', 'right' => '0'],
        'displayHeaderFooter' => false,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    file_put_contents($mainJob, json_encode([
        'html' => str_replace('\\', '/', $mainHtml), 'out' => str_replace('\\', '/', $mainPdf),
        'chrome' => $chrome, 'margin' => $margins,
        'displayHeaderFooter' => true, 'headerTemplate' => $headerTpl, 'footerTemplate' => $footerTpl,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // ---- render obou částí přes Node/puppeteer ----
    $nodeRun = function (string $jobPath) use ($TOOLS_DIR) {
        $cmd = implode(' ', array_map('escapeshellarg', ['node', $TOOLS_DIR . '/render-pdf.mjs', $jobPath])) . ' 2>&1';
        @exec($cmd, $o, $rc);
        return [$rc, $o];
    };
    [$rc1, $o1] = $nodeRun($coverJob);
    [$rc2, $o2] = $nodeRun($mainJob);
    if (!is_file($coverPdf) || !is_file($mainPdf)) {
        throw new RuntimeException("Chrome render selhal (cover rc={$rc1}, main rc={$rc2}): " . implode(' | ', array_merge($o1, $o2)));
    }

    // ---- GhostScript: spoj titulku+tělo + optimalizace (subset fontů, komprese,
    //      volitelný downsample obrázků na image_dpi — kvalita vs. velikost) ----
    $imgDpi = (int) ($CFG['chrome']['image_dpi'] ?? 200);
    $gsArgs = [$gs, '-sDEVICE=pdfwrite', '-dCompatibilityLevel=1.5', '-dPDFSETTINGS=/printer',
        '-dSubsetFonts=true', '-dCompressFonts=true', '-dDetectDuplicateImages=true'];
    if ($imgDpi > 0 && $imgDpi < 300) {
        $gsArgs = array_merge($gsArgs, [
            '-dDownsampleColorImages=true', '-dColorImageResolution=' . $imgDpi, '-dColorImageDownsampleThreshold=1.0',
            '-dDownsampleGrayImages=true', '-dGrayImageResolution=' . $imgDpi, '-dGrayImageDownsampleThreshold=1.0',
        ]);
    }
    $gsArgs = array_merge($gsArgs, ['-dNOPAUSE', '-dBATCH', '-dQUIET', '-sOutputFile=' . $tmpFinal, $coverPdf, $mainPdf]);
    $gcmd = implode(' ', array_map('escapeshellarg', $gsArgs)) . ' 2>&1';
    @exec($gcmd, $go, $grc);
    if (!is_file($tmpFinal) || filesize($tmpFinal) === 0) {
        throw new RuntimeException("GhostScript merge selhal (rc={$grc}): " . implode(' | ', $go));
    }

    $pages = gsPageCount($gs, $tmpFinal);

    // ---- atomický zápis do output_dir (retry kvůli Windows zámkům) ----
    $outPath = $OUT_DIR . DIRECTORY_SEPARATOR . $base . $OUT_SUFFIX . '.pdf';
    $pdfData = file_get_contents($tmpFinal);
    $written = false; $lastErr = '';
    for ($attempt = 0; $attempt < 8; $attempt++) {
        $fh = @fopen($outPath, 'wb');
        if ($fh !== false) { fwrite($fh, $pdfData); fclose($fh); $written = true; break; }
        $e = error_get_last(); $lastErr = $e['message'] ?? 'unknown';
        usleep(250000);
    }
    if (!$written) { throw new RuntimeException("Nelze zapsat {$outPath} ({$lastErr})"); }

    // ---- úklid temp ----
    foreach ([$coverHtml, $mainHtml, $coverPdf, $mainPdf, $coverJob, $mainJob, $tmpFinal] as $f) { @unlink($f); }
    @rmdir($work);

    return [
        'base' => $base, 'title' => $title, 'out' => $outPath,
        'pages' => $pages, 'size_kb' => round(filesize($outPath) / 1024, 1),
        'codeFontPt' => round($codeFontPt, 2), 'maxCodeW' => $maxCodeWidth,
        'version' => $meta['version'], 'date' => $meta['date'], 'tocItems' => count($toc),
    ];
}

// =====================================================================
//  Vyrenderuj jeden dokument (mPDF — alternativní renderer 'mpdf')
// =====================================================================
function renderDocument(string $mdPath): array
{
    global $OUT_DIR, $OUT_SUFFIX, $SRC_DIR, $AUTHOR, $COMPANY, $BRAND, $CFG, $TOOLS_DIR;

    $base = pathinfo($mdPath, PATHINFO_FILENAME);
    $md   = file_get_contents($mdPath);
    if ($md === false) { throw new RuntimeException("Nelze číst {$mdPath}"); }
    $md = str_replace("\xEF\xBB\xBF", '', $md); // strip BOM

    $meta  = parseMeta($md);
    $split = splitTitle($md);
    $title = configTextReplaceText($split['title']);   // titulka/hlavička/metadata stejně jako tělo

    // poznámky pod čarou: vyřízni definice, očísluj reference (před parserem)
    $fn = preprocessFootnotes($split['body']);
    $GLOBALS['FN_ORDER'] = $fn['order'];

    // mermaid bloky → PNG (před parserem; nahradí se za ![](png))
    $body = preprocessMermaid($fn['body']);

    $parsed       = mdToHtml($body);
    $bodyHtml     = $parsed['html'];
    $toc          = $parsed['toc'];
    $maxCodeWidth = $parsed['maxCodeWidth'];

    $bodyHtml = applyGlyphSubstitutions($bodyHtml);
    $bodyHtml = str_replace('<!--/fig-->', '', $bodyHtml);  // interní marker popisků pryč

    // Oddělovací čáry mezi kapitolami jsou po zavedení stránkových zlomů zbytečné:
    // zahodit <hr> stojící těsně před H1/H2 (zlom oddělí sám) i osamocený na konci.
    $bodyHtml = preg_replace('~<hr\s*/?>\s*(?=<h[12]\b)~', '', $bodyHtml);
    $bodyHtml = preg_replace('~<hr\s*/?>\s*$~', '', $bodyHtml);
    $bodyHtml .= renderFootnotesHtml($fn['order'], $fn['defs']);

    // ---- Velikost písma kódu (default: NEzmenšovat → dlouhé řádky se zalomí) ----
    $codeFontPt = computeCodeFontPt($maxCodeWidth);

    // ---- Tabulkový font: docs jsou table-heavy a široké -------------------
    $tableFontPt = 8.9;

    $css = buildCss($tableFontPt, $codeFontPt);

    // ---- Titulní strana (fialová, logo dole uprostřed) ----
    $genDate = date($CFG['date_format'] ?? 'j. n. Y');
    $purpose = $meta['purpose'] ? '<div class="cover-purpose">' . mdInline($meta['purpose']) . '</div>' : '';
    $purpose = applyGlyphSubstitutions($purpose);

    // popisky řádků metadat z configu (překlad); prázdné hodnoty se vynechají
    $MS  = $CFG['strings']['meta'] ?? [];
    $rows = [];
    $rows[] = [$MS['document'] ?? 'Dokument', htmlspecialchars($base, ENT_QUOTES, 'UTF-8') . '.md'];
    if ($meta['version']) { $rows[] = [$MS['version'] ?? 'Verze', mdInline($meta['version'])]; }
    if ($meta['date'])    { $rows[] = [$MS['date'] ?? 'Datum', htmlspecialchars($meta['date'], ENT_QUOTES, 'UTF-8')]; }
    if ($AUTHOR !== '')   { $rows[] = [$MS['author'] ?? 'Autor', htmlspecialchars($AUTHOR, ENT_QUOTES, 'UTF-8')]; }
    if ($COMPANY !== '')  { $rows[] = [$MS['company'] ?? 'Společnost', htmlspecialchars($COMPANY, ENT_QUOTES, 'UTF-8')]; }
    $rows[] = [$MS['generated'] ?? 'Vygenerováno', $genDate];

    $metaRows = '';
    $lastIdx  = count($rows) - 1;
    foreach ($rows as $i => $r) {
        $trCls = ($i === $lastIdx) ? ' class="last"' : '';
        $metaRows .= '<tr' . $trCls . '><td class="cover-meta-label">'
                  . htmlspecialchars($r[0], ENT_QUOTES, 'UTF-8') . '</td>'
                  . '<td class="cover-meta-value">' . $r[1] . '</td></tr>';
    }
    $metaRows = configTextReplaceHtml($metaRows);

    // eyebrow nad titulkem: „{doc_kind} · {brand}"
    $dkRaw   = (string) ($CFG['doc_kind'] ?? '');
    $dk      = htmlspecialchars($dkRaw, ENT_QUOTES, 'UTF-8');
    $eyebrow = $BRAND !== ''
        ? ($dk !== '' ? $dk . ' &#183; ' : '') . htmlspecialchars($BRAND, ENT_QUOTES, 'UTF-8')
        : $dk;

    // Logo (bílý wordmark, VEKTOROVÉ SVG) — dole uprostřed titulní strany.
    // mPDF SVG parser zvládá paths/rect; používáme kopii s číselnými rozměry
    // (logo-clean.svg). PNG fallback pro případ chybějícího SVG.
    // Cesty z configu; když nejsou, sáhne se po výchozím logu enginu (vedle skriptu).
    $logoSvg = $CFG['logo']['svg'] ?? null;
    $logoPng = $CFG['logo']['png'] ?? null;
    if ($logoSvg === null && $logoPng === null) {
        $logoSvg = $TOOLS_DIR . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'logo-clean.svg';
        $logoPng = $TOOLS_DIR . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'logo-white.png';
    }
    $logoFile = ($logoSvg && is_file($logoSvg)) ? $logoSvg
              : (($logoPng && is_file($logoPng)) ? $logoPng : null);
    $logoHtml = '';
    if ($logoFile !== null) {
        $logoSrc  = htmlspecialchars($logoFile, ENT_QUOTES, 'UTF-8');
        // POZN: mPDF respektuje position:absolute jen u PŘÍMÝCH potomků body.
        // Titulka je full-bleed (margin 0 → strana 210×297 mm), logo dole
        // uprostřed ~22 mm nad spodním krajem: top = 297 − 22 − ~19 ≈ 262 mm.
        $logoHtml = '<div style="position:absolute;left:0;top:262mm;width:210mm;text-align:center;">'
                  . '<img src="' . $logoSrc . '" style="width:42mm;" alt="' . htmlspecialchars($COMPANY, ENT_QUOTES, 'UTF-8') . '" />'
                  . '</div>';
    }

    $cover = <<<HTML
{$logoHtml}
<div class="cover">
  <div class="cover-band">
    <div class="cover-rule"></div>
    <div class="cover-eyebrow">{$eyebrow}</div>
    <h1 class="cover-title">{$title}</h1>
    {$purpose}
    <table class="cover-meta" cellspacing="0" cellpadding="0">
      {$metaRows}
    </table>
  </div>
</div>
HTML;

    // ---- Obsah (TOC) — jen úroveň H2; nativní mPDF TOC (tečky + čísla stran) ----
    $tocH2   = array_values(array_filter($toc, fn ($t) => $t['level'] === 2));
    $showToc = count($tocH2) >= 4;

    // ---- mPDF ----
    $tmpDir = sys_get_temp_dir() . '/md2pdf-mpdf';
    @mkdir($tmpDir, 0775, true);

    // Vlastní VOLNĚ LICENCOVANÉ fonty z tools/fonts (mPDF je EMBEDUJE do PDF jako
    // subset → dokument vypadá stejně všude; lze legálně šířit i komerčně):
    //  - Montserrat (text, SIL OFL): geometrický bezpatkový brand font, plná
    //    čeština, pravé řezy R/B/I/BI.
    //  - JetBrains Mono (kód/diagramy, SIL OFL): monospace s box-drawing znaky
    //    (─│┌▼►…) — kompletní sada v mono šířce, takže ASCII diagramy drží.
    //  - DejaVu Sans (bundlováno v mPDF, volné): jediná záloha pro glyfy mimo
    //    Montserrat (✓ ✗ ◆ ★ ⚠ ✚ ☑ ∩ …). Ostatní DejaVu řezy maže cleanup-mpdf-fonts.php.
    $defCfg   = (new \Mpdf\Config\ConfigVariables())->getDefaults();
    $defFonts = (new \Mpdf\Config\FontVariables())->getDefaults();
    // Ponech z defaultní fontdata JEN 'dejavusans'. Ostatní default fonty
    // (dejavusansmono, dejavusanscondensed, sun-exta…) mažeme přes cleanup-mpdf-fonts.php
    // → kdyby zůstaly registrované, mPDF by je při substituci zkusil načíst a shodil
    // render (Cannot find TTF …).
    $fontData = array_intersect_key($defFonts['fontdata'], ['dejavusans' => 1]);
    $fontData['montserrat'] = [
        'R' => 'Montserrat-Regular.ttf', 'B' => 'Montserrat-Bold.ttf',
        'I' => 'Montserrat-Italic.ttf', 'BI' => 'Montserrat-BoldItalic.ttf',
    ];
    // JetBrains Mono nemá pravou kurzívu → I/BI mapujeme na R/B.
    $fontData['jetbrainsmono'] = [
        'R' => 'JetBrainsMono-Regular.ttf', 'B' => 'JetBrainsMono-Bold.ttf',
        'I' => 'JetBrainsMono-Regular.ttf', 'BI' => 'JetBrainsMono-Bold.ttf',
    ];

    $mpdf = new \Mpdf\Mpdf([
        'mode'              => 'utf-8',
        'format'            => 'A4',
        'margin_left'       => 18,
        'margin_right'      => 18,
        'margin_top'        => 20,
        'margin_bottom'     => 18,
        'margin_header'     => 8,
        'margin_footer'     => 9,
        'default_font_size' => 10.3,
        'default_font'      => 'montserrat',
        'tempDir'           => $tmpDir,
        'autoLangToFont'    => false,
        'autoScriptToLang'  => false,
        'fontDir'           => array_merge($defCfg['fontDir'], [__DIR__ . '/fonts']),
        'fontdata'          => $fontData,
        // Generické CSS rodiny musí mířit na fonty, které v repu ZŮSTÁVAJÍ po
        // cleanup-mpdf-fonts.php. mPDF defaultně mapuje sans-serif→DejaVuSansCondensed,
        // monospace→DejaVuSansMono, serif→DejaVuSerif — ty mažeme, takže přemapujeme
        // na Montserrat / JetBrains Mono / DejaVu Sans.
        'sans_fonts'        => ['montserrat', 'dejavusans'],
        'serif_fonts'       => ['dejavusans'],
        'mono_fonts'        => ['jetbrainsmono', 'dejavusans'],
        // chybějící glyfy (✓ ✗ ◆ ⚠ …) dober z DejaVu Sans — Montserrat je nemá;
        // v kódových blocích se neuplatní (JetBrains Mono má box-drawing kompletní).
        'useSubstitutions'  => true,
        'backupSubsFont'    => ['dejavusans'],
    ]);

    $mpdf->SetTitle($title);
    if ($AUTHOR !== '') { $mpdf->SetAuthor($AUTHOR); }
    $mpdf->SetCreator(($BRAND !== '' ? $BRAND . ' ' : '') . 'md2pdf.php (mPDF)');
    $mpdf->SetSubject($BRAND !== '' ? $BRAND . ' — ' . $title : $title);

    // Kerning ZAP — mPDF ho má defaultně vypnutý; Chrome kerní vždy. Bez něj
    // působí text „jinak" (volnější mezery u párů Te/Va/Wa…). Sjednotí to vzhled.
    $mpdf->useKerning = true;

    // tabulky: zmenši, pokud přetékají; opakuj hlavičku přes stránky
    $mpdf->shrink_tables_to_fit = 1;
    $mpdf->use_kwt = true; // keep-with-table (repeat thead)
    $mpdf->defaultheaderline = 0;
    $mpdf->defaultfooterline = 0;

    // Hlavička: vlevo brand · titul, vpravo společnost (fialový branding)
    $hdrTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $hdrBrand = $BRAND !== ''
        ? '<span style="color:' . tc('primary') . ';font-weight:700;">' . htmlspecialchars($BRAND, ENT_QUOTES, 'UTF-8')
          . '</span> &nbsp;&#183;&nbsp; '
        : '';
    $headerHtml =
        '<table style="width:100%;border-bottom:0.5pt solid ' . tc('border') . ';'
        . 'font-size:8pt;color:' . tc('muted') . ';"><tr>'
        . '<td style="text-align:left;">' . $hdrBrand . $hdrTitle . '</td>'
        . '<td style="text-align:right;width:34mm;color:' . tc('primary') . ';font-weight:700;">'
        . htmlspecialchars($COMPANY, ENT_QUOTES, 'UTF-8') . '</td>'
        . '</tr></table>';

    // Patička: společnost · strana · typ dokumentu + datum (texty z configu)
    $pageLabel  = htmlspecialchars($CFG['strings']['page_label'] ?? 'Strana', ENT_QUOTES, 'UTF-8');
    $footKind   = $dkRaw !== '' ? mb_strtolower($dkRaw, 'UTF-8') : '';
    $footRight  = ($footKind !== '' ? htmlspecialchars($footKind, ENT_QUOTES, 'UTF-8') . ' &#183; ' : '')
                . $genDate;
    $footerHtml =
        '<table style="width:100%;border-top:0.5pt solid ' . tc('border') . ';'
        . 'font-size:8pt;color:' . tc('muted') . ';padding-top:1mm;"><tr>'
        . '<td style="text-align:left;color:' . tc('primary') . ';font-weight:700;">'
        . htmlspecialchars($COMPANY, ENT_QUOTES, 'UTF-8') . '</td>'
        . '<td style="text-align:center;">' . $pageLabel . ' {PAGENO} / {nbpg}</td>'
        . '<td style="text-align:right;">' . $footRight . '</td>'
        . '</tr></table>';

    // Pojmenovaná hlavička/patička — přiřadí se až tělu přes AddPageByArray
    // (přiřazení při otevření strany → hlavička se vykreslí; SetHTMLHeader volaný
    // uprostřed strany by se chytl až od další strany).
    $mpdf->DefHTMLHeaderByName('mainhdr', $headerHtml);
    $mpdf->DefHTMLFooterByName('mainftr', $footerHtml);

    $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);

    // ---- Titulní strana: FULL-BLEED (margin 0, purpurová přes celou A4) BEZ
    // hlavičky/patičky/čísla stránky — stejně jako chrome renderer. Titulce
    // nepřiřazujeme žádnou hlavičku/patičku → zůstane čistá.
    // Band na výšku celé strany; .cover bez page-breaku (stranu 2 zakládáme ručně).
    $mpdf->WriteHTML('.cover-band{height:297mm;} .cover{page-break-after:auto;}', \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->AddPageByArray([
        'mgl' => 0, 'mgr' => 0, 'mgt' => 0, 'mgb' => 0, 'mgh' => 0, 'mgf' => 0,
    ]);
    $mpdf->WriteHTML($cover, \Mpdf\HTMLParserMode::HTML_BODY);

    // ---- Obsah + tělo: zpět normální okraje + běžící hlavička/patička;
    // čísla stran začínají od 1 (resetpagenum), {nbpg} = počet stran v této
    // skupině (bez titulky) → patička jako u chrome („Strana 1 / N").
    $mpdf->AddPageByArray([
        'mgl' => 18, 'mgr' => 18, 'mgt' => 20, 'mgb' => 18, 'mgh' => 8, 'mgf' => 9,
        'ohname' => 'mainhdr', 'ehname' => 'mainhdr',
        'ofname' => 'mainftr', 'efname' => 'mainftr',
        'ohvalue' => 1, 'ehvalue' => 1, 'ofvalue' => 1, 'efvalue' => 1,
        'resetpagenum' => 1,
    ]);
    if ($showToc) {
        $mpdf->WriteHTML(mpdfTocCss(), \Mpdf\HTMLParserMode::HEADER_CSS);
        $mpdf->WriteHTML(
            mpdfNativeTocBody($bodyHtml, $tocH2, (string) ($CFG['strings']['toc_title'] ?? 'Obsah')),
            \Mpdf\HTMLParserMode::HTML_BODY,
        );
    } else {
        $mpdf->WriteHTML($bodyHtml, \Mpdf\HTMLParserMode::HTML_BODY);
    }

    $outPath = $OUT_DIR . DIRECTORY_SEPARATOR . $base . $OUT_SUFFIX . '.pdf';
    // Render do paměti a zapiš atomicky s retry — Windows občas drží zámek na
    // cílovém PDF (antivir / náhledový handler / GhostScript) → "Resource
    // temporarily unavailable". Retry to spolehlivě obejde.
    $pdfData = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
    $written = false;
    $lastErr = '';
    for ($attempt = 0; $attempt < 8; $attempt++) {
        $fh = @fopen($outPath, 'wb');
        if ($fh !== false) {
            fwrite($fh, $pdfData);
            fclose($fh);
            $written = true;
            break;
        }
        $e = error_get_last();
        $lastErr = $e['message'] ?? 'unknown';
        usleep(250000); // 0,25 s
    }
    if (!$written) {
        throw new RuntimeException("Nelze zapsat {$outPath} ({$lastErr})");
    }

    return [
        'base'        => $base,
        'title'       => $title,
        'out'         => $outPath,
        'pages'       => $mpdf->page,
        'size_kb'     => round(filesize($outPath) / 1024, 1),
        'codeFontPt'  => round($codeFontPt, 2),
        'maxCodeW'    => $maxCodeWidth,
        'version'     => $meta['version'],
        'date'        => $meta['date'],
        'tocItems'    => count($toc),
    ];
}

// =====================================================================
//  COMBINE režim — VÍCE .md → JEDEN PDF
//  ---------------------------------------------------------------------
//  Aktivuje se klíčem `combine.enabled => true` v configu. Sloučí všechny
//  zdrojové .md (v pořadí dle volitelného `combine.index` souboru, jinak dle
//  glob/abecedy) do JEDNOHO dokumentu: jedna titulní strana (z configu),
//  jeden průběžný obsah (H1 kapitoly + H2 sekce), stránkový zlom před každou
//  kapitolou (H1), cross-chapter `.md` odkazy jako klikací interní kotvy.
//
//  Mimo combine (klíč nezadán) se NIC z tohoto nevolá → engine se chová přesně
//  jako dřív (jeden PDF na soubor).
// =====================================================================

// Pořadí kapitol z index souboru (### skupiny + číslované [název](NN_Name.md)).
// Vrací seznam basenames v požadovaném pořadí; soubory mimo index se doplní
// volajícím na konec.
function combineParseIndexOrder(string $indexPath): array
{
    $order = [];
    if (!is_file($indexPath)) { return $order; }
    foreach (file($indexPath) as $line) {
        $t = trim($line);
        if (preg_match('/^\d+[a-z]?[.)]\s+\[[^\]]+\]\(([^)]+\.md)\)/u', $t, $m)
            || preg_match('/^[-*]\s+\[[^\]]+\]\(([^)]+\.md)\)/u', $t, $m)) {
            $order[] = pathinfo($m[1], PATHINFO_FILENAME);
        }
    }
    return $order;
}

// Seřaď soubory dle indexu; soubory mimo index připoj na konec (abecedně).
function combineOrderFiles(array $files): array
{
    global $CFG, $SRC_DIR;
    $indexName = $CFG['combine']['index'] ?? null;
    $byBase = [];
    foreach ($files as $f) { $byBase[pathinfo($f, PATHINFO_FILENAME)] = $f; }

    if (!$indexName) {
        ksort($byBase, SORT_STRING);
        return array_values($byBase);
    }

    $indexPath = $SRC_DIR . DIRECTORY_SEPARATOR . $indexName;
    $ordered = [];
    foreach (combineParseIndexOrder($indexPath) as $base) {
        if (isset($byBase[$base])) { $ordered[] = $byBase[$base]; unset($byBase[$base]); }
    }
    // zbytek (mimo index) na konec, abecedně
    ksort($byBase, SORT_STRING);
    foreach ($byBase as $f) { $ordered[] = $f; }
    return $ordered;
}

// Sestav tělo sloučeného dokumentu (mapa cross-chapter kotev, spojení, footnotes,
// mermaid dle rendereru). Vrací ['html','toc','maxCodeWidth'].
function buildCombinedBody(array $files, string $renderer): array
{
    global $CFG;

    // 1) mapa base → slug prvního H1 (cíl cross-chapter odkazů)
    $bases = [];
    foreach ($files as $f) {
        $md = str_replace("\xEF\xBB\xBF", '', (string) file_get_contents($f));
        $h1 = null;
        foreach (preg_split('/\r\n|\r|\n/', $md) as $ln) {
            if (preg_match('/^#\s+(.*)$/', trim($ln), $mm)) { $h1 = trim($mm[1]); break; }
        }
        $bases[strtolower(pathinfo($f, PATHINFO_FILENAME))] = $h1 !== null ? mdSlug($h1) : '';
    }
    $GLOBALS['MD2PDF_COMBINE'] = ['bases' => $bases];

    // 2) spoj surová těla (H1 zůstává → kapitolový nadpis + zlom)
    $combined = '';
    foreach ($files as $f) {
        $md = str_replace("\xEF\xBB\xBF", '', (string) file_get_contents($f));
        $combined .= rtrim($md) . "\n\n";
    }

    // 3) poznámky pod čarou přes CELÝ dokument (globální číslování)
    $fn = preprocessFootnotes($combined);
    $GLOBALS['FN_ORDER'] = $fn['order'];

    if ($renderer === 'chrome') {
        // mermaid → vektorové SVG (inline)
        $svgStore = [];
        $body = $fn['body'];
        if (($CFG['mermaid']['enabled'] ?? true) !== false && strpos($body, 'mermaid') !== false) {
            $mmdc = locateMmdc();
            if ($mmdc) {
                $body = preg_replace_callback(
                    MERMAID_FENCE_RE,
                    function ($m) use (&$svgStore, $mmdc) {
                        $svg = renderMermaidToSvg($m[2], $mmdc);
                        if ($svg === null) { return $m[0]; }
                        $i = count($svgStore);
                        $svgStore[$i] = ['svg' => $svg, 'h' => mermaidFenceHeight($m[1])];
                        return '![](mermaidsvg:' . $i . ')';
                    },
                    $body
                );
            }
        }
        $parsed   = mdToHtml($body);
        $bodyHtml = applyGlyphSubstitutions($parsed['html']);
        $bodyHtml = preg_replace_callback('/<img\s+src="mermaidsvg:(\d+)"[^>]*>/i',
            function ($m) use ($svgStore) {
                $i = (int) $m[1];
                if (!isset($svgStore[$i])) { return ''; }
                return responsiveSvg(file_get_contents($svgStore[$i]['svg']), $svgStore[$i]['h']);
            }, $bodyHtml);
    } else {
        $body     = preprocessMermaid($fn['body']);  // mermaid → PNG
        $parsed   = mdToHtml($body);
        $bodyHtml = applyGlyphSubstitutions($parsed['html']);
    }

    $bodyHtml = str_replace('<!--/fig-->', '', $bodyHtml);
    $bodyHtml = preg_replace('~<hr\s*/?>\s*(?=<h[12]\b)~', '', $bodyHtml);
    $bodyHtml = preg_replace('~<hr\s*/?>\s*$~', '', $bodyHtml);
    $bodyHtml .= renderFootnotesHtml($fn['order'], $fn['defs']);

    return ['html' => $bodyHtml, 'toc' => $parsed['toc'], 'maxCodeWidth' => $parsed['maxCodeWidth']];
}

// Titulní blok pro combine (eyebrow/titul/podtitul/meta řádky z configu).
function combineCoverParts(): array
{
    global $CFG, $AUTHOR, $COMPANY, $BRAND;
    $C        = $CFG['combine'] ?? [];
    $title    = htmlspecialchars(configTextReplaceText((string) ($C['title'] ?? ($CFG['strings']['default_title'] ?? 'Dokument'))), ENT_QUOTES, 'UTF-8');
    $subtitle = (string) ($C['subtitle'] ?? '');
    $purpose  = $subtitle !== ''
        ? '<div class="cover-purpose">' . applyGlyphSubstitutions(mdInline($subtitle)) . '</div>'
        : '';

    $dkRaw   = (string) ($CFG['doc_kind'] ?? '');
    $dk      = htmlspecialchars($dkRaw, ENT_QUOTES, 'UTF-8');
    $eyebrow = $BRAND !== ''
        ? ($dk !== '' ? $dk . ' &#183; ' : '') . htmlspecialchars($BRAND, ENT_QUOTES, 'UTF-8')
        : $dk;

    $today = date($CFG['date_format'] ?? 'j. n. Y');
    // Vlastní řádky: combine.meta_rows = [[label, valueHtml], …] (value smí
    // obsahovat HTML/odkazy; token {date} se nahradí datem). Jinak default.
    $rows = $C['meta_rows'] ?? null;
    if ($rows === null) {
        $MS   = $CFG['strings']['meta'] ?? [];
        $rows = [];
        if ($AUTHOR !== '')  { $rows[] = [$MS['author'] ?? 'Autor', htmlspecialchars($AUTHOR, ENT_QUOTES, 'UTF-8')]; }
        if ($COMPANY !== '') { $rows[] = [$MS['company'] ?? 'Společnost', htmlspecialchars($COMPANY, ENT_QUOTES, 'UTF-8')]; }
        $rows[] = [$MS['generated'] ?? 'Vygenerováno', $today];
    } else {
        foreach ($rows as &$r) { $r[1] = str_replace('{date}', $today, (string) $r[1]); }
        unset($r);
    }
    $metaRows = '';
    $last     = count($rows) - 1;
    foreach ($rows as $i => $r) {
        $cls = $i === $last ? ' class="last"' : '';
        $metaRows .= '<tr' . $cls . '><td class="cover-meta-label">'
                  . htmlspecialchars((string) $r[0], ENT_QUOTES, 'UTF-8') . '</td>'
                  . '<td class="cover-meta-value">' . $r[1] . '</td></tr>';
    }
    return ['eyebrow' => $eyebrow, 'title' => $title, 'purpose' => $purpose,
            'metaRows' => configTextReplaceHtml($metaRows)];
}

// Průběžný obsah pro combine (H1 kapitoly tučně, H2 sekce odsazené).
function combineTocHtml(array $toc): string
{
    global $CFG;
    if (!$toc) { return ''; }
    $tocTitle = htmlspecialchars($CFG['strings']['toc_title'] ?? 'Obsah', ENT_QUOTES, 'UTF-8');
    $h = '<div class="toc"><div class="toc-title">' . $tocTitle . '</div>' . "\n";
    foreach ($toc as $t) {
        $txt = applyGlyphSubstitutions(mdInline($t['text']));
        $cls = ((int) $t['level'] === 1) ? 'toc-h1' : 'toc-h2 toc-h2-sub';
        $h  .= '<div class="' . $cls . '"><a href="#' . $t['slug'] . '">' . $txt . "</a></div>\n";
    }
    $h .= "</div>\n";
    return $h;
}

// Doplňkové CSS pro combine TOC (dvě úrovně) — připojí se k hlavnímu CSS.
function combineTocCss(): string
{
    return '.toc-h1 { margin: 4mm 0 1mm 0; font-size: 12pt; font-weight: 700; }'
        . '.toc-h1 a { color: ' . tc('primary') . '; text-decoration: none; }'
        . '.toc-h2-sub { margin: 1mm 0 1mm 6mm; font-size: 10.2pt; }'
        . '.toc-h2-sub a { color: ' . tc('muted2') . '; text-decoration: none; }';
}

// ---- NATIVNÍ mPDF TOC (jen mpdf renderer): tečky + čísla stránek -----------
// CSS pro nativní TOC. mPDF přiřazuje položkám třídy .mpdf_toc_level_N.
function mpdfTocCss(): string
{
    // ⚠️ mPDF má vlastní default styly (vendor/mpdf/mpdf/data/mpdf.css):
    //     span.mpdf_toc_t_level_0 { font-weight:bold }
    //     span.mpdf_toc_t_level_1 { font-style:italic; font-weight:bold }
    // Text položky je v <span class="mpdf_toc_t_level_N"> (uvnitř <a>), takže
    // přebití tučnosti/italiky MUSÍ cílit přímo na tyto spany — div/a se na text
    // nedostane. Stejná specificita + pozdější pořadí = naše pravidla vyhrají.
    return '.toc-title { color:' . tc('primary') . '; font-size:17pt; font-weight:700; margin:0 0 5mm 0; }'
        // úroveň 0 = kapitoly: primární barva tématu, tučné
        . 'div.mpdf_toc_level_0 { margin:1.6mm 0 0.6mm 0; font-size:9.6pt; }'
        . 'a.mpdf_toc_a { text-decoration:none; }'
        . 'span.mpdf_toc_t_level_0 { font-weight:bold; font-style:normal; color:' . tc('primary') . '; }'
        . 'span.mpdf_toc_p_level_0 { font-weight:bold; font-style:normal; color:' . tc('primary') . '; }'
        // úroveň 1 = podkapitoly: OBYČEJNÉ, bez italiky a bez tučného
        . 'div.mpdf_toc_level_1 { margin:0.6mm 0 0.6mm 6mm; font-size:8.8pt; }'
        . 'span.mpdf_toc_t_level_1 { font-weight:normal; font-style:normal; color:' . tc('muted2') . '; }'
        . 'span.mpdf_toc_p_level_1 { font-weight:normal; font-style:normal; color:' . tc('muted2') . '; }';
}

// Sestaví tělo s nativním mPDF TOC: před každý nadpis odpovídající TOC položce
// vloží <tocentry> a na začátek <tocpagebreak> (mPDF doplní tečky + čísla stránek).
// Úroveň se normalizuje od nejmenší přítomné (single: H2→0; combine: H1→0, H2→1).
//
// @param array<array{level:int,text:string,slug:string}> $entries
function mpdfNativeTocBody(string $bodyHtml, array $entries, string $tocTitle): string
{
    if (!$entries) { return $bodyHtml; }
    $minLevel = min(array_map(static fn ($t) => (int) $t['level'], $entries));
    foreach ($entries as $t) {
        $plain = trim(html_entity_decode(strip_tags(mdInline($t['text'])), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $plain = htmlspecialchars($plain, ENT_QUOTES, 'UTF-8');
        $lvl   = max(0, (int) $t['level'] - $minLevel);
        $entry = '<tocentry content="' . $plain . '" level="' . $lvl . '" />';
        $bodyHtml = preg_replace(
            '~(<h[1-6][^>]*\bid="' . preg_quote((string) $t['slug'], '~') . '")~u',
            $entry . '$1',
            $bodyHtml,
            1,
        );
    }
    // toc-preHTML je HTML zakódované do atributu → dvojí escape (mPDF jednou odkóduje).
    $preInner = "<div class='toc-title'>" . htmlspecialchars($tocTitle, ENT_QUOTES, 'UTF-8') . '</div>';
    $pre      = htmlspecialchars($preInner, ENT_QUOTES, 'UTF-8');
    // toc-*-value="-1" → mPDF na stránkách obsahu vynuluje hlavičku i patičku
    // (HTMLFooter='' v _beginpage) → žádné číslo stránky, žádná patička = čisté
    // přední listy. Tělo za obsahem si drží vlastní mainhdr/mainftr a číslování
    // od 1 (nastaveno v AddPageByArray před zápisem těla) → 1..N jen na textu.
    return '<tocpagebreak'
        . ' toc-odd-header-value="-1" toc-even-header-value="-1"'
        . ' toc-odd-footer-value="-1" toc-even-footer-value="-1"'
        . ' toc-preHTML="' . $pre . '" links="on" />' . $bodyHtml;
}

/**
 * Zapíše velké HTML po blocích ukončených na bezpečné hranici nadpisu. mPDF uvnitř
 * AdjustHTML používá PCRE nad celým vstupem jednoho WriteHTML(); rozsáhlý combine
 * dokument proto může překročit pcre.backtrack_limit, i když je výsledné HTML platné.
 */
function mpdfWriteHtmlChunks(\Mpdf\Mpdf $mpdf, string $html, int $maxBytes = 250000): void
{
    $parts = preg_split('~(?=<tocentry\b)~u', $html, -1, PREG_SPLIT_NO_EMPTY);
    if ($parts === false || count($parts) < 2) {
        $parts = preg_split('~(?=<h[1-6]\b)~u', $html, -1, PREG_SPLIT_NO_EMPTY);
    }
    if ($parts === false || $parts === []) {
        $parts = [$html];
    }

    $chunks = [];
    $chunk = '';
    foreach ($parts as $part) {
        if ($chunk !== '' && strlen($chunk) + strlen($part) > $maxBytes) {
            $chunks[] = $chunk;
            $chunk = '';
        }
        $chunk .= $part;
    }
    if ($chunk !== '') {
        $chunks[] = $chunk;
    }

    foreach ($chunks as $htmlChunk) {
        $mpdf->WriteHTML($htmlChunk, \Mpdf\HTMLParserMode::HTML_BODY);
    }
}

// ---- COMBINE: mPDF renderer -------------------------------------------
function renderCombined(array $files): array
{
    global $OUT_DIR, $AUTHOR, $COMPANY, $BRAND, $CFG, $TOOLS_DIR;

    $built        = buildCombinedBody($files, 'mpdf');
    $bodyHtml     = $built['html'];
    $toc          = $built['toc'];
    $maxCodeWidth = $built['maxCodeWidth'];

    $codeFontPt = computeCodeFontPt($maxCodeWidth);
    $css = buildCss(8.9, $codeFontPt);

    $cov     = combineCoverParts();
    $genDate = date($CFG['date_format'] ?? 'j. n. Y');

    // logo (stejně jako jednodokumentový mPDF renderer)
    $logoSvg = $CFG['logo']['svg'] ?? null;
    $logoPng = $CFG['logo']['png'] ?? null;
    if ($logoSvg === null && $logoPng === null) {
        $logoSvg = $TOOLS_DIR . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'logo-clean.svg';
        $logoPng = $TOOLS_DIR . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'logo-white.png';
    }
    $logoFile = ($logoSvg && is_file($logoSvg)) ? $logoSvg
              : (($logoPng && is_file($logoPng)) ? $logoPng : null);
    $logoHtml = '';
    if ($logoFile !== null) {
        $logoSrc  = htmlspecialchars($logoFile, ENT_QUOTES, 'UTF-8');
        $logoHtml = '<div style="position:absolute;left:0;top:262mm;width:210mm;text-align:center;">'
                  . '<img src="' . $logoSrc . '" style="width:42mm;" alt="' . htmlspecialchars($COMPANY, ENT_QUOTES, 'UTF-8') . '" />'
                  . '</div>';
    }

    $cover = <<<HTML
{$logoHtml}
<div class="cover">
  <div class="cover-band">
    <div class="cover-rule"></div>
    <div class="cover-eyebrow">{$cov['eyebrow']}</div>
    <h1 class="cover-title">{$cov['title']}</h1>
    {$cov['purpose']}
    <table class="cover-meta" cellspacing="0" cellpadding="0">
      {$cov['metaRows']}
    </table>
  </div>
</div>
HTML;

    $tmpDir = sys_get_temp_dir() . '/md2pdf-mpdf';
    @mkdir($tmpDir, 0775, true);

    $defCfg   = (new \Mpdf\Config\ConfigVariables())->getDefaults();
    $defFonts = (new \Mpdf\Config\FontVariables())->getDefaults();
    // Ponech jen 'dejavusans' (fallback na symboly) — ostatní default DejaVu/Free
    // řezy maže cleanup-mpdf-fonts.php; bez prořezu by mPDF zkusil načíst smazaný
    // soubor při substituci a shodil render.
    $fontData = array_intersect_key($defFonts['fontdata'], ['dejavusans' => 1]);
    $fontData['montserrat'] = [
        'R' => 'Montserrat-Regular.ttf', 'B' => 'Montserrat-Bold.ttf',
        'I' => 'Montserrat-Italic.ttf', 'BI' => 'Montserrat-BoldItalic.ttf',
    ];
    $fontData['jetbrainsmono'] = [
        'R' => 'JetBrainsMono-Regular.ttf', 'B' => 'JetBrainsMono-Bold.ttf',
        'I' => 'JetBrainsMono-Regular.ttf', 'BI' => 'JetBrainsMono-Bold.ttf',
    ];

    $mpdf = new \Mpdf\Mpdf([
        'mode'              => 'utf-8',
        'format'            => 'A4',
        'margin_left'       => 18,
        'margin_right'      => 18,
        'margin_top'        => 20,
        'margin_bottom'     => 18,
        'margin_header'     => 8,
        'margin_footer'     => 9,
        'default_font_size' => 10.3,
        'default_font'      => 'montserrat',
        'tempDir'           => $tmpDir,
        'autoLangToFont'    => false,
        'autoScriptToLang'  => false,
        'fontDir'           => array_merge($defCfg['fontDir'], [__DIR__ . '/fonts']),
        'fontdata'          => $fontData,
        // Generické rodiny na ponechané fonty (po cleanup-mpdf-fonts.php).
        'sans_fonts'        => ['montserrat', 'dejavusans'],
        'serif_fonts'       => ['dejavusans'],
        'mono_fonts'        => ['jetbrainsmono', 'dejavusans'],
        'useSubstitutions'  => true,
        'backupSubsFont'    => ['dejavusans'],
    ]);

    $title = html_entity_decode($cov['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $mpdf->SetTitle($title);
    if ($AUTHOR !== '') { $mpdf->SetAuthor($AUTHOR); }
    $mpdf->SetCreator(($BRAND !== '' ? $BRAND . ' ' : '') . 'md2pdf.php (mPDF)');
    $mpdf->SetSubject($BRAND !== '' ? $BRAND . ' — ' . $title : $title);

    $mpdf->useKerning = true;
    $mpdf->shrink_tables_to_fit = 1;
    $mpdf->use_kwt = true;
    $mpdf->defaultheaderline = 0;
    $mpdf->defaultfooterline = 0;

    $dkRaw    = (string) ($CFG['doc_kind'] ?? '');
    $hdrTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $hdrBrand = $BRAND !== ''
        ? '<span style="color:' . tc('primary') . ';font-weight:700;">' . htmlspecialchars($BRAND, ENT_QUOTES, 'UTF-8') . '</span> &nbsp;&#183;&nbsp; '
        : '';
    $headerHtml =
        '<table style="width:100%;border-bottom:0.5pt solid ' . tc('border') . ';font-size:8pt;color:' . tc('muted') . ';"><tr>'
        . '<td style="text-align:left;">' . $hdrBrand . $hdrTitle . '</td>'
        . '<td style="text-align:right;width:34mm;color:' . tc('primary') . ';font-weight:700;">'
        . htmlspecialchars($COMPANY, ENT_QUOTES, 'UTF-8') . '</td>'
        . '</tr></table>';

    $pageLabel = htmlspecialchars($CFG['strings']['page_label'] ?? 'Strana', ENT_QUOTES, 'UTF-8');
    $footKind  = $dkRaw !== '' ? mb_strtolower($dkRaw, 'UTF-8') : '';
    $footRight = ($footKind !== '' ? htmlspecialchars($footKind, ENT_QUOTES, 'UTF-8') . ' &#183; ' : '') . $genDate;
    $footerHtml =
        '<table style="width:100%;border-top:0.5pt solid ' . tc('border') . ';font-size:8pt;color:' . tc('muted') . ';padding-top:1mm;"><tr>'
        . '<td style="text-align:left;color:' . tc('primary') . ';font-weight:700;">'
        . htmlspecialchars($COMPANY, ENT_QUOTES, 'UTF-8') . '</td>'
        . '<td style="text-align:center;">' . $pageLabel . ' {PAGENO} / {nbpg}</td>'
        . '<td style="text-align:right;">' . $footRight . '</td>'
        . '</tr></table>';

    $mpdf->DefHTMLHeaderByName('mainhdr', $headerHtml);
    $mpdf->DefHTMLFooterByName('mainftr', $footerHtml);

    $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->WriteHTML(mpdfTocCss(), \Mpdf\HTMLParserMode::HEADER_CSS);

    // Titulka full-bleed bez furniture
    $mpdf->WriteHTML('.cover-band{height:297mm;} .cover{page-break-after:auto;}', \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->AddPageByArray(['mgl' => 0, 'mgr' => 0, 'mgt' => 0, 'mgb' => 0, 'mgh' => 0, 'mgf' => 0]);
    $mpdf->WriteHTML($cover, \Mpdf\HTMLParserMode::HTML_BODY);

    // Obsah + tělo s běžícími okraji + hlavičkou/patičkou
    $mpdf->AddPageByArray([
        'mgl' => 18, 'mgr' => 18, 'mgt' => 20, 'mgb' => 18, 'mgh' => 8, 'mgf' => 9,
        'ohname' => 'mainhdr', 'ehname' => 'mainhdr',
        'ofname' => 'mainftr', 'efname' => 'mainftr',
        'ohvalue' => 1, 'ehvalue' => 1, 'ofvalue' => 1, 'efvalue' => 1,
        'resetpagenum' => 1,
    ]);
    mpdfWriteHtmlChunks(
        $mpdf,
        mpdfNativeTocBody($bodyHtml, $toc, (string) ($CFG['strings']['toc_title'] ?? 'Obsah')),
    );

    $outName = (string) ($CFG['combine']['output'] ?? 'combined.pdf');
    $outPath = $OUT_DIR . DIRECTORY_SEPARATOR . $outName;
    $pdfData = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
    $written = false; $lastErr = '';
    for ($attempt = 0; $attempt < 8; $attempt++) {
        $fh = @fopen($outPath, 'wb');
        if ($fh !== false) { fwrite($fh, $pdfData); fclose($fh); $written = true; break; }
        $e = error_get_last(); $lastErr = $e['message'] ?? 'unknown';
        usleep(250000);
    }
    if (!$written) { throw new RuntimeException("Nelze zapsat {$outPath} ({$lastErr})"); }

    return [
        'base' => pathinfo($outName, PATHINFO_FILENAME), 'title' => $title, 'out' => $outPath,
        'pages' => $mpdf->page, 'size_kb' => round(filesize($outPath) / 1024, 1),
        'codeFontPt' => round($codeFontPt, 2), 'maxCodeW' => $maxCodeWidth,
        'chapters' => count($files), 'tocItems' => count($toc),
    ];
}

// ---- COMBINE: Chrome renderer -----------------------------------------
function renderCombinedChrome(array $files): array
{
    global $OUT_DIR, $AUTHOR, $COMPANY, $BRAND, $CFG, $TOOLS_DIR;

    $chrome = chromeExe();
    $gs     = ghostscriptExe();
    if ($chrome === null) { throw new RuntimeException("Chrome/Edge nenalezen ('renderer'=>'mpdf' nebo nastav 'chrome'=>['exe'=>…])"); }
    if ($gs === null)     { throw new RuntimeException("GhostScript nenalezen ('renderer'=>'mpdf' nebo nastav 'chrome'=>['gs'=>…])"); }

    $built        = buildCombinedBody($files, 'chrome');
    $bodyHtml     = $built['html'];
    $toc          = $built['toc'];
    $maxCodeWidth = $built['maxCodeWidth'];

    $codeFontPt = computeCodeFontPt($maxCodeWidth);
    $css = buildCss(8.9, $codeFontPt);

    $cov     = combineCoverParts();
    $title   = html_entity_decode($cov['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $genDate = date($CFG['date_format'] ?? 'j. n. Y');

    $logoSvg = $CFG['logo']['svg'] ?? null;
    $logoPng = $CFG['logo']['png'] ?? null;
    if ($logoSvg === null && $logoPng === null) {
        $logoSvg = $TOOLS_DIR . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'logo-clean.svg';
        $logoPng = $TOOLS_DIR . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'logo-white.png';
    }
    $logoFile = ($logoSvg && is_file($logoSvg)) ? $logoSvg : (($logoPng && is_file($logoPng)) ? $logoPng : null);
    $logoHtml = '';
    if ($logoFile !== null) {
        $logoUrl  = 'file:///' . str_replace('\\', '/', $logoFile);
        $logoHtml = '<div class="cover-logo-bottom"><img src="' . htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8') . '" alt="" /></div>';
    }
    $cover = <<<HTML
<div class="cover">
  <div class="cover-band">
    <div class="cover-rule"></div>
    <div class="cover-eyebrow">{$cov['eyebrow']}</div>
    <h1 class="cover-title">{$cov['title']}</h1>
    {$cov['purpose']}
    <table class="cover-meta" cellspacing="0" cellpadding="0">
      {$cov['metaRows']}
    </table>
    {$logoHtml}
  </div>
</div>
HTML;

    $tocHtml = combineTocHtml($toc);

    $fontsDir = str_replace('\\', '/', $TOOLS_DIR) . '/fonts';
    $fontFace = '@font-face{font-family:"montserrat";src:url("file:///' . $fontsDir . '/Montserrat-Regular.ttf");font-weight:normal;font-style:normal;font-display:block;}'
        . '@font-face{font-family:"montserrat";src:url("file:///' . $fontsDir . '/Montserrat-Bold.ttf");font-weight:bold;font-style:normal;font-display:block;}'
        . '@font-face{font-family:"montserrat";src:url("file:///' . $fontsDir . '/Montserrat-Italic.ttf");font-weight:normal;font-style:italic;font-display:block;}'
        . '@font-face{font-family:"montserrat";src:url("file:///' . $fontsDir . '/Montserrat-BoldItalic.ttf");font-weight:bold;font-style:italic;font-display:block;}'
        . '@font-face{font-family:"jetbrainsmono";src:url("file:///' . $fontsDir . '/JetBrainsMono-Regular.ttf");font-weight:normal;font-display:block;}'
        . '@font-face{font-family:"jetbrainsmono";src:url("file:///' . $fontsDir . '/JetBrainsMono-Bold.ttf");font-weight:bold;font-display:block;}'
        . '*{ -webkit-print-color-adjust:exact !important; print-color-adjust:exact !important; }';
    $coverCss = '@page{ size:A4; margin:0; }'
        . 'html,body{ margin:0; padding:0; width:101%; height:297mm; overflow:hidden; background:' . tc('cover_bg') . '; }'
        . '.cover{ page-break-after:auto; }'
        . '.cover-band{ box-sizing:border-box; width:101%; height:297mm; display:flex; flex-direction:column; }'
        . '.cover-logo-bottom{ margin-top:auto; text-align:center; padding-top:8mm; }'
        . '.cover-logo-bottom img{ width:42mm; }';
    $mainCss = '@page{ size:A4; }'
        . 'html,body{ margin:0; padding:0; }'
        . '.toc{ page-break-after:always; }'
        . '.toc-title{ margin-top:0; }'
        . combineTocCss()
        . '.fig svg{ max-width:100%; height:auto; }'
        . '.fig img{ box-sizing:border-box; max-width:100%; }'
        . 'h1.pb, h2.pb, div.pb + h1, div.pb + h2,'
        . '.toc + h1, .toc + h2,'
        . 'body > h1:first-child, body > h2:first-child{ margin-top:0; padding-top:0; }';
    $mkDoc = function (string $extraCss, string $inner) use ($css, $fontFace): string {
        return "<!DOCTYPE html>\n<html lang=\"cs\"><head><meta charset=\"utf-8\">\n<style>\n"
            . $css . "\n" . $fontFace . "\n" . $extraCss . "\n</style>\n</head>\n<body>\n"
            . $inner . "\n</body></html>\n";
    };

    $work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'md2pdf-chrome-combine-' . getmypid();
    @mkdir($work, 0775, true);
    $coverHtml = $work . DIRECTORY_SEPARATOR . 'cover.html';
    $mainHtml  = $work . DIRECTORY_SEPARATOR . 'main.html';
    $coverPdf  = $work . DIRECTORY_SEPARATOR . 'cover.pdf';
    $mainPdf   = $work . DIRECTORY_SEPARATOR . 'main.pdf';
    $coverJob  = $work . DIRECTORY_SEPARATOR . 'cover-job.json';
    $mainJob   = $work . DIRECTORY_SEPARATOR . 'main-job.json';
    $tmpFinal  = $work . DIRECTORY_SEPARATOR . 'final.pdf';
    file_put_contents($coverHtml, $mkDoc($coverCss, $cover));
    file_put_contents($mainHtml,  $mkDoc($mainCss, $tocHtml . "\n" . $bodyHtml));

    $pageLabel = htmlspecialchars($CFG['strings']['page_label'] ?? 'Strana', ENT_QUOTES, 'UTF-8');
    $dkRaw  = (string) ($CFG['doc_kind'] ?? '');
    $hBrand = htmlspecialchars($BRAND, ENT_QUOTES, 'UTF-8');
    $hTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $hComp  = htmlspecialchars($COMPANY, ENT_QUOTES, 'UTF-8');
    $footKind  = $dkRaw !== '' ? mb_strtolower($dkRaw, 'UTF-8') : '';
    $footRight = ($footKind !== '' ? htmlspecialchars($footKind, ENT_QUOTES, 'UTF-8') . ' &#183; ' : '') . $genDate;
    $headerTpl = '<div style="font-family:Arial,sans-serif;font-size:8pt;color:' . tc('muted') . ';width:100%;padding:0 18mm;box-sizing:border-box;">'
        . '<table style="width:100%;border-collapse:collapse;border-bottom:0.5pt solid ' . tc('border') . ';"><tr>'
        . '<td style="text-align:left;padding-bottom:1mm;"><span style="color:' . tc('primary') . ';font-weight:bold;">' . $hBrand . '</span>'
        . ($hBrand !== '' ? ' &#183; ' : '') . $hTitle . '</td>'
        . '<td style="text-align:right;color:' . tc('primary') . ';font-weight:bold;padding-bottom:1mm;width:40mm;">' . $hComp . '</td>'
        . '</tr></table></div>';
    $footerTpl = '<div style="font-family:Arial,sans-serif;font-size:8pt;color:' . tc('muted') . ';width:100%;padding:0 18mm;box-sizing:border-box;">'
        . '<table style="width:100%;border-collapse:collapse;border-top:0.5pt solid ' . tc('border') . ';"><tr>'
        . '<td style="text-align:left;color:' . tc('primary') . ';font-weight:bold;padding-top:1mm;">' . $hComp . '</td>'
        . '<td style="text-align:center;padding-top:1mm;">' . $pageLabel . ' <span class="pageNumber"></span> / <span class="totalPages"></span></td>'
        . '<td style="text-align:right;padding-top:1mm;">' . $footRight . '</td>'
        . '</tr></table></div>';

    $margins = $CFG['chrome']['margins'] ?? ['top' => '22mm', 'bottom' => '16mm', 'left' => '18mm', 'right' => '18mm'];
    file_put_contents($coverJob, json_encode([
        'html' => str_replace('\\', '/', $coverHtml), 'out' => str_replace('\\', '/', $coverPdf),
        'chrome' => $chrome, 'margin' => ['top' => '0', 'bottom' => '0', 'left' => '0', 'right' => '0'],
        'displayHeaderFooter' => false,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    file_put_contents($mainJob, json_encode([
        'html' => str_replace('\\', '/', $mainHtml), 'out' => str_replace('\\', '/', $mainPdf),
        'chrome' => $chrome, 'margin' => $margins,
        'displayHeaderFooter' => true, 'headerTemplate' => $headerTpl, 'footerTemplate' => $footerTpl,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $nodeRun = function (string $jobPath) use ($TOOLS_DIR) {
        $cmd = implode(' ', array_map('escapeshellarg', ['node', $TOOLS_DIR . '/render-pdf.mjs', $jobPath])) . ' 2>&1';
        @exec($cmd, $o, $rc);
        return [$rc, $o];
    };
    [$rc1, $o1] = $nodeRun($coverJob);
    [$rc2, $o2] = $nodeRun($mainJob);
    if (!is_file($coverPdf) || !is_file($mainPdf)) {
        throw new RuntimeException("Chrome render selhal (cover rc={$rc1}, main rc={$rc2}): " . implode(' | ', array_merge($o1, $o2)));
    }

    $imgDpi = (int) ($CFG['chrome']['image_dpi'] ?? 200);
    $gsArgs = [$gs, '-sDEVICE=pdfwrite', '-dCompatibilityLevel=1.5', '-dPDFSETTINGS=/printer',
        '-dSubsetFonts=true', '-dCompressFonts=true', '-dDetectDuplicateImages=true'];
    if ($imgDpi > 0 && $imgDpi < 300) {
        $gsArgs = array_merge($gsArgs, [
            '-dDownsampleColorImages=true', '-dColorImageResolution=' . $imgDpi, '-dColorImageDownsampleThreshold=1.0',
            '-dDownsampleGrayImages=true', '-dGrayImageResolution=' . $imgDpi, '-dGrayImageDownsampleThreshold=1.0',
        ]);
    }
    $gsArgs = array_merge($gsArgs, ['-dNOPAUSE', '-dBATCH', '-dQUIET', '-sOutputFile=' . $tmpFinal, $coverPdf, $mainPdf]);
    $gcmd = implode(' ', array_map('escapeshellarg', $gsArgs)) . ' 2>&1';
    @exec($gcmd, $go, $grc);
    if (!is_file($tmpFinal) || filesize($tmpFinal) === 0) {
        throw new RuntimeException("GhostScript merge selhal (rc={$grc}): " . implode(' | ', $go));
    }
    $pages = gsPageCount($gs, $tmpFinal);

    $outName = (string) ($CFG['combine']['output'] ?? 'combined.pdf');
    $outPath = $OUT_DIR . DIRECTORY_SEPARATOR . $outName;
    $pdfData = file_get_contents($tmpFinal);
    $written = false; $lastErr = '';
    for ($attempt = 0; $attempt < 8; $attempt++) {
        $fh = @fopen($outPath, 'wb');
        if ($fh !== false) { fwrite($fh, $pdfData); fclose($fh); $written = true; break; }
        $e = error_get_last(); $lastErr = $e['message'] ?? 'unknown';
        usleep(250000);
    }
    if (!$written) { throw new RuntimeException("Nelze zapsat {$outPath} ({$lastErr})"); }

    foreach ([$coverHtml, $mainHtml, $coverPdf, $mainPdf, $coverJob, $mainJob, $tmpFinal] as $f) { @unlink($f); }
    @rmdir($work);

    return [
        'base' => pathinfo($outName, PATHINFO_FILENAME), 'title' => $title, 'out' => $outPath,
        'pages' => $pages, 'size_kb' => round(filesize($outPath) / 1024, 1),
        'codeFontPt' => round($codeFontPt, 2), 'maxCodeW' => $maxCodeWidth,
        'chapters' => count($files), 'tocItems' => count($toc),
    ];
}

// Knihovní režim: při includu s definovanou konstantou MD2PDF_LIB_ONLY vystav
// jen funkce/proměnné a NEspouštěj CLI main. Pro běžné `php md2pdf.php` je to
// no-op (konstanta není definovaná), takže žádná změna chování.
if (defined('MD2PDF_LIB_ONLY') && MD2PDF_LIB_ONLY) { return; }

// =====================================================================
//  Main
// =====================================================================
$argFilter = $positional[0] ?? null;

$files = glob($SRC_DIR . DIRECTORY_SEPARATOR . $GLOB);
sort($files, SORT_STRING);

if ($argFilter) {
    $argBase = preg_replace('/\.md$/i', '', $argFilter);
    $files = array_values(array_filter($files, function ($f) use ($argBase) {
        return pathinfo($f, PATHINFO_FILENAME) === $argBase;
    }));
}

if (!$files) {
    fwrite(STDERR, "Žádné soubory odpovídající '{$GLOB}' nenalezeny v {$SRC_DIR}\n");
    exit(1);
}

// Renderer: 'chrome' (default — vektorový mermaid, full-bleed cover) nebo 'mpdf'.
// Když chrome chybí (Chrome/Edge nenalezen), spadne zpět na mPDF.
$renderer = strtolower((string) ($CFG['renderer'] ?? 'mpdf'));
if ($renderer === 'chrome' && chromeExe() === null) {
    fwrite(STDERR, "  (renderer=chrome: Chrome/Edge nenalezen — fallback na mPDF)\n");
    $renderer = 'mpdf';
}

echo ($BRAND !== '' ? $BRAND . ' ' : '') . "md2pdf — zdroj: {$SRC_DIR}\n";
echo "Výstup: {$OUT_DIR}  (renderer: {$renderer})\n";
echo str_repeat('-', 64) . "\n";

// ---- COMBINE režim: VÍCE .md → JEDEN PDF -----------------------------------
// Aktivní jen když config má `combine.enabled => true`. Filtr na jeden basename
// (poziční argument) v combine režimu nedává smysl → ignoruje se. Jinak (klíč
// nezadán) běží níže standardní smyčka jeden-PDF-na-soubor, beze změny.
if (($CFG['combine']['enabled'] ?? false) === true) {
    $ordered = combineOrderFiles($files);
    $outName = (string) ($CFG['combine']['output'] ?? 'combined.pdf');
    echo "Combine: " . count($ordered) . " souborů → {$outName}\n";
    try {
        $r = ($renderer === 'mpdf') ? renderCombined($ordered) : renderCombinedChrome($ordered);
        printf("Hotovo: %s  (%d str, %s kB, %d kapitol, %d TOC, kód %spt/maxW %d)\n",
            $r['out'], $r['pages'], $r['size_kb'], $r['chapters'], $r['tocItems'], $r['codeFontPt'], $r['maxCodeW']);
        exit(0);
    } catch (\Throwable $e) {
        fwrite(STDERR, "CHYBA: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
        exit(1);
    }
}

$results = [];
$hadError = false;
foreach ($files as $f) {
    $name = basename($f);
    echo "» {$name} ... ";
    try {
        $r = ($renderer === 'mpdf') ? renderDocument($f) : renderDocumentChrome($f);
        $results[] = $r;
        echo "OK  ({$r['pages']} str, {$r['size_kb']} kB, kód {$r['codeFontPt']}pt/maxW {$r['maxCodeW']})\n";
    } catch (\Throwable $e) {
        $hadError = true;
        echo "CHYBA: " . $e->getMessage() . "\n";
        fwrite(STDERR, $e->getTraceAsString() . "\n");
    }
}

echo str_repeat('-', 64) . "\n";
echo "Hotovo: " . count($results) . " PDF.\n";
foreach ($results as $r) {
    printf("  %-28s %s  (v%s, %s)  -> %d str\n",
        basename($r['out']),
        str_pad((string)$r['size_kb'] . ' kB', 10),
        $r['version'] ?? '?',
        $r['date'] ?? '?',
        $r['pages']);
}

exit($hadError ? 1 : 0);
