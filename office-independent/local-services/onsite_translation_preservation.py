"""Shared lexical and length checks for local OnSite translation and benchmark."""
import re


NUMBER_TOKEN = r"[+\-−]?(?:\d{1,3}(?:[ .,'’\u00a0\u202f]\d{3})+|\d+)(?:[.,]\d+)?"
NUMBER_RE = re.compile(rf"(?<!\d){NUMBER_TOKEN}(?!\d)")


AREA_ASCII_EXPONENT_RE = re.compile(r"(?i)(?:(?<=\d)|(?<!\w))(?:mm|мм|cm|см|m|м)2(?!\w)")


NUMBER_WORDS = {
    "nl": {"tien": "10", "negentien": "19", "twintig": "20"},
    "pl": {"dziesięć": "10", "dziesięciu": "10", "dziewiętnaście": "19", "dziewiętnastu": "19", "dwadzieścia": "20", "dwudziestych": "20"},
    "uk": {"десять": "10", "дев'ятнадцять": "19", "дев'ятнадцяти": "19", "двадцять": "20", "двадцятих": "20"},
    "cs": {"deset": "10", "devatenáct": "19", "devatenácti": "19", "dvacet": "20", "dvacátých": "20"},
    "ro": {"zece": "10", "nouăsprezece": "19", "douăzeci": "20"},
    "tr": {"on": "10", "yirmi": "20"},
    "en": {"ten": "10", "nineteen": "19", "twenty": "20"},
}


def _decade_tokens(text, language):
    value = text.casefold()
    if language == "ro":
        value = re.sub(r"\b(?:anii|anilor)\s+(19|20)(\d{2})\b",
                       lambda m: f" decade:{m.group(1)}{m.group(2)}s ", value)
    elif language == "nl":
        value = re.sub(r"\bjaren\s+(?:(19|20)(\d{2})|(\d{2}))\b",
                       lambda m: f" decade:{(m.group(1) or '19') + (m.group(2) or m.group(3))}s ", value)
    elif language == "cs":
        value = re.sub(r"\bdvacátých\s+let\b", " decade:1920s ", value)
    elif language == "pl":
        value = re.sub(r"\bdwudziestych\s+lat\b", " decade:1920s ", value)
    elif language == "en":
        value = re.sub(r"\b(19|20)(\d{2})s\b",
                       lambda m: f" decade:{m.group(1)}{m.group(2)}s ", value)
    return value


COMPOUND_NUMBER_PATTERNS = {
    "en": re.compile(
        r"\b(?:twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety)[ -]+"
        r"(?:one|two|three|four|five|six|seven|eight|nine)\b", re.I
    ),
}


def number_signature(text, language=None):
    normalized = AREA_ASCII_EXPONENT_RE.sub(lambda match: match.group()[:-1], text)
    compound_numbers = []
    if language in COMPOUND_NUMBER_PATTERNS:
        def preserve_compound(match):
            token = f" compound:{match.group(0).casefold().replace(' ', '-')} "
            compound_numbers.append(token.strip())
            return token
        normalized = COMPOUND_NUMBER_PATTERNS[language].sub(preserve_compound, normalized)
    if language in NUMBER_WORDS:
        normalized = _decade_tokens(normalized, language)
        for word, number in sorted(NUMBER_WORDS[language].items(),
                                   key=lambda item: len(item[0]), reverse=True):
            normalized = re.sub(rf"(?<!\w){re.escape(word)}(?!\w)",
                                f" {number} ", normalized, flags=re.IGNORECASE)
    decades = re.findall(r"\bdecade:\d{2,4}s\b", normalized)
    numeric_text = re.sub(r"\bdecade:\d{2,4}s\b", " ", normalized)
    numbers = [
        re.sub(r"[ \u00a0\u202f]", "", match.group())
        for match in NUMBER_RE.finditer(numeric_text)
    ]
    return numbers + decades + compound_numbers

UNIT_RULES = [
    ("mm2", r"mm(?:²|2)|мм(?:²|2)|square\s+millimeters?|square\s+millimetres?|millimeters?\s*(?:square|squared)|millimetres?\s*(?:square|squared)"),
    ("cm2", r"cm(?:²|2)|см(?:²|2)|square\s+centimeters?|square\s+centimetres?|centimeters?\s*(?:square|squared)|centimetres?\s*(?:square|squared)"),
    ("m2", r"m(?:²|2)|м(?:²|2)|square\s+meters?|square\s+metres?|meters?\s*(?:square|squared)|metres?\s*(?:square|squared)"),
    ("mm", r"mm|мм|millimeters?|millimetres?|milimeters?|milimetres?|milimetr(?:y|ů|ów|ow)?|milimet(?:er|ers|re|res|ro|ros|ri)|milimetro(?:s)?|milímetros?|milimetri|міліметр\w*|миллиметр\w*"),
    ("cm", r"cm|см|centimeters?|centimetres?|centymetr(?:y|ů|ów|ow)?|centimet(?:er|ers|re|res|ro|ros|ri)|centimetr(?:y|ů|ów|ow)?|centimetro(?:s)?|centímetros?|centimetri|santimet(?:er|re|ri|ro)?|сантиметр\w*"),
    ("kg", r"kg|кг|kilograms?|kilogram(?:y|ów|ow)?|кілограми|килограмм\w*"),
    ("g", r"g|г|grams?|gram(?:y|ów|ow)?|gramos?"),
    ("m", r"m|м|meters?|metres?|metr(?:y|ů|ów|ow)?|met(?:er|ers|re|res|ro|ros)|метр\w*|метри|metri"),
    ("l", r"l|л|lit(?:er|ers|re|res)|litro(?:s)?|litry|літр\w*"),
    ("%", r"%|percent(?:age)?|procent(?:y|ów|ow)?|відсот\w*|процент\w*"),
]
UNIT_PATTERN = re.compile(
    rf"(?<!\d)(?P<number>{NUMBER_TOKEN})(?:\s*)(?P<unit>" +
    "|".join(f"(?:{pattern})" for _, pattern in UNIT_RULES) +
    r")(?![\w])", re.IGNORECASE
)


# Lexical guard only: it flags missing/changed negation markers; it does not
# establish semantic equivalence, grammatical scope, or construction safety.
NEGATION_WORDS = {
    "en": {"not": "not", "no": "none", "never": "never", "without": "without"},
    "nl": {"niet": "not", "geen": "none", "nooit": "never", "zonder": "without", "niemand": "none", "niets": "none", "nergens": "none"},
    "pl": {"nie": "not", "żaden": "none", "żadna": "none", "żadne": "none", "nigdy": "never", "bez": "without", "nikt": "none", "nic": "none", "nigdzie": "none"},
    "uk": {"не": "not", "ні": "not", "жоден": "none", "жодна": "none", "ніколи": "never", "без": "without", "ніхто": "none", "ніщо": "none", "ніде": "none"},
    "cs": {"ne": "not", "žádný": "none", "žádná": "none", "nikdy": "never", "bez": "without", "nikdo": "none", "nic": "none", "nikde": "none"},
    "ro": {"nu": "not", "niciun": "none", "nicio": "none", "niciodată": "never", "fără": "without", "nimeni": "none", "nimic": "none", "nicăieri": "none"},
    "tr": {"değil": "not", "yok": "none", "asla": "never", "olmadan": "without", "kimse": "none"},
}


def negation_signature(text, language):
    words = NEGATION_WORDS[language]
    value = text.casefold()
    if language == "tr":
        value = re.sub(r"\bhiç\s+kimse\b", " kimse ", value)
    # Normalize negative concord one sentence at a time. This collapses
    # the paired pronoun+particle (e.g. Polish "nikt nie") but preserves
    # independent prohibitions in later sentences.
    markers = []
    for clause in re.split(r"(?<=[.!?;])\\s+", value):
        clause_markers = [
            words[word] for word in re.findall(r"\b\w+\b", clause)
            if word in words
        ]
        if language in {"pl", "uk", "cs", "ro"} and "none" in clause_markers and "not" in clause_markers:
            clause_markers.remove("not")
        markers.extend(clause_markers)
    return markers


def negations_preserved(source, translated, source_language, target_language):
    target = negation_signature(translated, target_language)
    if source_language is None:
        # Without a known source language, possible negation needs review;
        # never infer its meaning solely from an ambiguous multilingual token.
        return not target and not any(negation_signature(source, lang) for lang in NEGATION_WORDS)
    return negation_signature(source, source_language) == target

def measurement_signature(text):
    result = []
    for match in UNIT_PATTERN.finditer(text):
        raw_unit = match.group("unit").casefold()
        canonical = None
        for name, pattern in UNIT_RULES:
            if re.fullmatch(pattern, raw_unit, re.IGNORECASE):
                canonical = name
                break
        if canonical is not None:
            result.append((re.sub(r"[ \u00a0\u202f]", "", match.group("number")), canonical))
    return result


MAX_INPUT_TOKENS = 512
MAX_OUTPUT_TOKENS = 256


class TranslationLengthError(ValueError):
    pass


def enforce_input_length(tokens):
    if len(tokens) > MAX_INPUT_TOKENS:
        raise TranslationLengthError("input_token_limit")


def enforce_output_length(tokens):
    # The decoder may omit its end token from the returned hypothesis.
    # Near the limit, fail conservatively rather than publish partial text.
    if len(tokens) >= MAX_OUTPUT_TOKENS - 1:
        raise TranslationLengthError("output_token_limit")


