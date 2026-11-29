"""
Группы категорий в словах владельца (этап 2 плана docs/IMPROVEMENT_PLAN_2026-11-28.md): «сколько продуктов питания», «в группе
Напитки», «oziq-ovqat mahsulotlari», «Ичимликлар гуруҳида». Разбирает программа, а не модель.

Группа понимается в двух случаях:
- названа так, что это не может быть одна категория: «продукты питания», «красота и здоровье», «сладости и снеки»;
- рядом стоит слово «группа» (guruh, group): «группа Напитки». После слова «категория» — только полное название группы, если
  такой категории нет: владелец видит на экране одно слово «категория» и может написать «в категории Продукты».

Просто «напитки» — категория «Напитки», как и раньше: в группе «Напитки» ещё и чай с кофе, и молча добавлять их нельзя. Если
название категории и группы похоже, ответ называет оба числа (also_group).

Основы — как в category_words: латиницей, «=» на конце — слово целиком.
"""
from __future__ import annotations

import re
from dataclasses import dataclass

from app.services import categories
from app.services.category_words import _word_fits, latin

# Полные названия группы (слова подряд, союзы «и / va / and» не считаются).
_FULL: dict[str, tuple[str, ...]] = {
    "food": ("produkt pitan", "oziq-ovqat", "oziq ovqat", "eda=", "edy=", "edu=", "food=", "foods=", "foodstuff"),
    "drinks": ("napitki=", "napitkov=", "ichimlik", "drinks="),
    "sweets": ("sladost snek", "shirinlik gazak", "sweets snacks"),
    "kids": ("detskoe=", "detskogo=", "detskomu=", "detskim=", "bolalar mahsulot", "kids="),
    "beauty": ("krasot zdorov", "gozallik salomatlik", "beauty health", "health beauty"),
    "household": ("dlya doma=", "uy uchun", "for home=", "for the home="),
    "fashion": ("odezhd obuv sumk", "kiyim poyabzal sumk", "clothes shoes bags"),
    "other": ("prochee=", "prochie=", "prochih=", "prochego=", "prochem=", "boshqalar="),
}
# Только рядом со словом «группа».
_SHORT: dict[str, tuple[str, ...]] = {
    "food": ("produkt", "oziq", "ovqat", "eda", "grocer"),
    "drinks": ("napit", "drink", "beverage"),
    "sweets": ("sladost", "shirinlik", "sweet", "snek", "gazak", "snack"),
    "kids": ("detsk", "bolalar", "children", "baby", "kid"),
    "beauty": ("krasot", "zdorov", "gozallik", "salomatlik", "beauty", "health"),
    "household": ("doma=", "dom=", "uy=", "home=", "household"),
    "fashion": ("odezhd", "kiyim", "cloth"),
    "other": ("proch", "boshqa", "other"),
}
# После слова «категория» — название с экрана, хотя само по себе это слово значит и «все товары».
_AFTER_CATEGORY = {**_FULL, "food": _FULL["food"] + ("produkty=",)}
# Без слова «группа» это ещё не группа: «напитки» и «детское» — скорее категории, «для дома» — «Товары для дома».
_NEEDS_MARKER = ("drinks", "kids", "household")
_AND = ("i", "va", "and")
_SKIP = re.compile(r"^(?:tovar\w*|mahsulot\w*|of|the|products?)$")
_GROUP = re.compile(r"^(?:grupp\w*|guruh\w*|group)$")
_CATEGORY = re.compile(r"^(?:kategor\w*|category)$")
_MARKER_FIRST = re.compile(r"^(?:grupp\w*|kategori(?:i|ya|yu|ey))$")     # «группа Напитки»; «Ichimliklar guruhi» — наоборот
_GROUP_ANY = re.compile(r"\b(?:grupp\w*|guruh\w*|groups?)\b")


@dataclass(frozen=True)
class Named:
    codes: tuple[str, ...]          # коды групп в порядке программы
    rest: str                       # слова владельца без названий групп (латиницей); групп нет — текст как есть
    marker: bool                    # названа со словом «группа»


def _span(phrase: str, words: list[str], start: int) -> list[int] | None:
    """Номера слов, на которые легла фраза, начиная ровно со start (союзы между словами пропускаются)."""
    used, i = [], start
    for n, stem in enumerate(phrase.split()):
        while n and i < len(words) and words[i] in _AND:
            i += 1
        if i >= len(words) or not _word_fits(words[i], stem):
            return None
        used.append(i)
        i += 1
    return list(range(used[0], used[-1] + 1))


def _best(names: dict[str, tuple[str, ...]], words: list[str], starts) -> tuple[str, list[int]] | None:
    """Самое длинное название группы, которое начинается в одном из мест starts."""
    found = [(code, span) for start in starts for code, phrases in names.items() for phrase in phrases
             if (span := _span(phrase, words, start))]
    return max(found, key=lambda f: len(f[1])) if found else None


def _by_marker(words: list[str], at: int) -> tuple[str, list[int]] | None:
    """Название рядом со словом «группа» / «категория» (номер at)."""
    is_group = bool(_GROUP.match(words[at]))
    names = [_FULL, _SHORT] if is_group else [_AFTER_CATEGORY]

    def after():
        start = at + 1
        while start < len(words) and _SKIP.match(words[start]):
            start += 1
        return next((hit for part in names if (hit := _best(part, words, [start]))), None)

    def before():
        end = at - 1
        while end >= 0 and _SKIP.match(words[end]):
            end -= 1
        for part in names:
            hits = [hit for start in range(max(0, end - 4), end + 1)
                    if (hit := _best(part, words, [start])) and end <= hit[1][-1] < at]
            if hits:
                return max(hits, key=lambda h: len(h[1]))
        return None

    if _MARKER_FIRST.match(words[at]):
        hit = after()
    elif words[at] in ("group", "category"):
        hit = before() or after()
    else:
        hit = before()
    if hit and not is_group and hit[0] == "drinks":
        return None                     # «категория Напитки» — категория
    return hit


def _places(words: list[str], name: str) -> set[int]:
    """Номера слов текста, на которых стоит имя целиком (бренд «Food Master», своя категория «Еда для кошек»)."""
    part = re.findall(r"[a-z0-9-]+", latin(name))
    return {i + k for i in range(len(words) - len(part) + 1) if part and words[i:i + len(part)] == part for k in range(len(part))}


def _for_someone(words: list[str], span: list[int]) -> bool:
    """«Еда для кошек», «cat food» — корм, а не группа «Продукты»."""
    after = words[span[-1] + 1:span[-1] + 2]
    return after in (["dlya"], ["for"]) or (words[span[0]] in ("food", "foods") and span[0] > 0
                                            and words[span[0] - 1] in ("cat", "dog", "pet", "baby"))


def named(text: str | None, not_groups=()) -> Named:
    """Группы, названные в тексте, и остальные слова. not_groups — имена, слова которых группой не считаются: бренды и свои
    категории владельца (бренд Food Master — не группа «Продукты»); в остальных словах они остаются."""
    words = re.findall(r"[a-z0-9-]+", latin(text or ""))
    taken = set().union(*(_places(words, name) for name in not_groups))
    codes: set[str] = set()
    used: set[int] = set()
    marker = False
    for at, word in enumerate(words):
        if _GROUP.match(word) or _CATEGORY.match(word):
            hit = _by_marker(words, at)
            while hit and not taken & set(hit[1]):
                codes.add(hit[0])
                used.update(hit[1], [at])
                marker = marker or bool(_GROUP.match(word))
                # «в группах Напитки и Детское»: вторая группа подряд (раньше ответ был только об одной).
                start = hit[1][-1] + 1
                more = _GROUP.match(word) and at < start < len(words) and words[start] in _AND
                hit = _best(_FULL, words, [start + 1]) if more else None
    clear = {code: phrases for code, phrases in _FULL.items() if code not in _NEEDS_MARKER}
    for start in range(len(words)):
        hit = _best(clear, words, [start]) if start not in used else None
        if hit and hit[0] == "food" and _for_someone(words, hit[1]):
            continue
        if hit and not (used | taken) & set(hit[1]):
            codes.add(hit[0])
            used.update(hit[1])
    if not codes:
        return Named((), text or "", False)
    rest = " ".join(w for n, w in enumerate(words) if n not in used)
    return Named(tuple(c for c in categories.GROUP_BY_CODE if c in codes), rest, marker)


def only_group(query: str | None, own=()) -> tuple[str, ...]:
    """Запрос — название группы целиком («продукты питания», «группа Напитки»). Есть другие слова («еда для кошек») или это
    своя категория владельца (own) — ()."""
    if any(latin(query) == latin(name) for name in own):
        return ()
    found = named(query)
    left = [w for w in found.rest.split() if not re.match(r"^(?:tovar\w*|mahsulot\w*|products?|i|va|and|vse|barcha|all)$", w)]
    return found.codes if not left else ()


def own_names(text: str | None, brands, own) -> list[str]:
    """Имена для named(not_groups): бренды и свои категории владельца. Имя, которое само — название группы («Продукты»),
    уступает группе; только «в категории Продукты» (без слова «группа») — своя категория."""
    said = latin(text or "")
    exact = bool(re.search(r"\b(?:kategor|categor)", said)) and not _GROUP_ANY.search(said)
    same = {name for name in (*brands, *own) if only_group(name) or only_group(f"группа {name}")}
    return [b for b in brands if b not in same] + [c for c in own if exact or c not in same]


def mentions_group(text: str | None) -> bool:
    """В тексте есть слово «группа» («какие у нас группы?», «nechta guruh bor?»)."""
    return bool(_GROUP_ANY.search(latin(text or "")))


def home_said(text: str | None) -> bool:
    """«Товары для дома» без слова «группа» — категория «Товары для дома» (а группа «Для дома» шире)."""
    words = re.findall(r"[a-z0-9-]+", latin(text or ""))
    return _best({"household": _FULL["household"]}, words, range(len(words))) is not None


def also_group(text: str | None, cats: list[str]) -> str:
    """Категория названа словом, похожим на название её группы («напитки», «детские товары», «для дома») — код группы, чтобы
    назвать и её число. «В категории Напитки» — владелец уже уточнил: ""."""
    if len(cats) != 1 or re.search(r"\b(?:kategor|categor)", latin(text or "")):
        return ""
    return {"drink": "drinks", "baby": "kids", "home": "household"}.get(categories.kind_of_category(cats[0]), "")
