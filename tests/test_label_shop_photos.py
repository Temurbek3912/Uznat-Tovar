"""Разбор снимков магазина по товарам (scripts/label_shop_photos.py): группы по виду, чтение объёма, ключ товара."""
from __future__ import annotations

import numpy as np

from scripts.label_shop_photos import (best_match, brand_similar, canonical_brands, cluster, core_tokens,
                                       draft_runs, fold, group_sizes, match_score, most_common, norm_volume,
                                       pick_evenly, product_key, ranges, tokens)


def unit(*values: float) -> np.ndarray:
    v = np.array(values, dtype=np.float32)
    return v / np.linalg.norm(v)


# ------------------------------------------------------------------ группы по виду кадра


def test_cluster_keeps_similar_frames_together_and_splits_on_a_different_product():
    a, b = unit(1, 0), unit(0, 1)
    assert cluster(np.stack([a, a, a, b, b]), 0.9) == [0, 0, 0, 1, 1]


def test_cluster_of_empty_input_is_empty():
    assert cluster(np.zeros((0, 4), dtype=np.float32), 0.9) == []


def test_cluster_does_not_drift_from_one_product_to_another():
    """Полная связь: кадр входит в группу, только если похож на ВСЕ её кадры. Через среднее группа «уползает»:
    цепочка из слегка отличающихся кадров склеилась бы в одну группу разных товаров."""
    steps = [unit(np.cos(t * 0.25), np.sin(t * 0.25)) for t in range(8)]
    groups = cluster(np.stack(steps), 0.97)
    assert groups[0] != groups[-1]
    assert max(groups) >= 3


def test_group_sizes_counts_frames_per_group():
    assert group_sizes([0, 0, 1, 2, 2, 2]) == {0: 2, 1: 1, 2: 3}


# ------------------------------------------------------------------ чтение названия и объёма


def test_fold_writes_cyrillic_brand_the_same_way_as_latin():
    assert fold("ХАЙДРОЛАЙФ").split() == fold("Haidrolaif").split()


def test_tokens_drop_short_and_empty_words():
    assert tokens("Coca-Cola  the  1") == ["coca", "cola"]


def test_norm_volume_reads_the_usual_sizes():
    assert norm_volume("1.5 L") == "1.5l"
    assert norm_volume("1,5 л") == "1.5l"
    assert norm_volume("1500 ml") == "1.5l"
    assert norm_volume("250 ml") == "0.25l"
    assert norm_volume("500 г") == "0.5kg"
    assert norm_volume("1 kg") == "1kg"


def test_norm_volume_keeps_the_decimal_comma():
    """«1,5 л» без этого становится «5 л»: запятую съедает чистка знаков раньше, чем находится число."""
    assert norm_volume("1,5 л") == norm_volume("1.5 l")


def test_norm_volume_of_unreadable_text_is_empty():
    assert norm_volume("") == ""
    assert norm_volume("нет размера") == ""
    assert norm_volume("1.5") == ""


def test_core_tokens_keep_only_what_tells_products_apart():
    assert core_tokens("Coca-Cola Zero 1.5 l", "Coca-Cola") == ["zero"]
    assert core_tokens("Coca-Cola", "Coca-Cola") == []


def test_product_key_separates_flavours_and_sizes_but_not_name_wording():
    classic = product_key("Coca-Cola", "Coca-Cola Classic", "1.5 L")
    zero = product_key("Coca-Cola", "Coca-Cola Zero", "1,5 л")
    small = product_key("Coca-Cola", "Coca-Cola Classic", "0,5 л")
    assert classic != zero and classic != small
    assert product_key("Coca-Cola", "Coca Cola classic", "1500 ml") == classic


def test_product_key_without_brand_falls_back_to_the_first_word_of_the_name():
    assert product_key("", "Hydrolife water", "0,5 л").startswith("hydrolife|")


# ------------------------------------------------------------------ сопоставление с каталогом


def test_match_score_is_the_share_of_words_found_in_the_catalog_name():
    assert match_score("Red Bull", "Red Bull Energy Drink 250 мл") == 1.0
    assert match_score("Red Bull", "Pepsi 1 л") == 0.0
    assert 0.0 < match_score("Coca-Cola Zero", "Coca-Cola Classic 1,5 л") < 1.0


def test_match_score_of_empty_reading_is_zero():
    assert match_score("", "Pepsi") == 0.0


def test_best_match_picks_the_shortest_name_among_equally_good():
    catalog = [("1", "A", "Pepsi 1 л очень длинное название"), ("2", "B", "Pepsi"), ("3", "C", "Fanta")]
    product_id, sku, name, score = best_match("Pepsi", catalog)
    assert (product_id, sku, name, score) == ("2", "B", "Pepsi", 1.0)


def test_best_match_of_unknown_product_scores_zero():
    assert best_match("Lactel Sutim", [("1", "A", "Pepsi")])[3] == 0.0


# ------------------------------------------------------------------ марка прочитана с ошибками


def test_brand_similar_forgives_misreadings_of_one_brand():
    """Большая модель читает надпись с ошибками: это всё «Черноголовка» с одной полки."""
    for wrong in ("Черноголов", "Чернооловка", "Берноголовка", "ЧЕРНОГОЛОВА"):
        assert brand_similar("ЧЕРНОГОЛОВКА", wrong), wrong
    for wrong in ("MISAFFO", "Muisaffo", "musaffi"):
        assert brand_similar("Musaffo", wrong), wrong


def test_brand_similar_keeps_different_brands_apart():
    assert not brand_similar("Coca-Cola", "Pepsi")
    assert not brand_similar("Lactel", "Hydrolife")
    assert not brand_similar("Fanta", "Santal")


def test_brand_similar_with_an_empty_reading_is_false():
    assert not brand_similar("", "Pepsi")
    assert not brand_similar("Pepsi", "   ")


def test_canonical_brands_bring_misreadings_to_the_most_common_spelling():
    heads = canonical_brands(["Bonduelle", "Bonduelle", "Bondelle", "Bordelle", "Pepsi"])
    assert heads["Bondelle"] == "Bonduelle"
    assert heads["Bordelle"] == "Bonduelle"
    assert heads["Pepsi"] == "Pepsi"


def test_most_common_prefers_the_frequent_reading_and_then_the_longer_one():
    assert most_common(["", "Lactel", "Lactel", "Lacte"]) == "Lactel"
    assert most_common(["abc", "abcdef"]) == "abcdef"
    assert most_common(["", ""]) == ""


# ------------------------------------------------------------------ подходы съёмки


def test_draft_runs_split_when_frames_are_not_alike_at_all():
    runs = draft_runs([1.0, 0.5], ["Pepsi", "Fanta"], ["1l", "1l"])
    assert runs == [0, 1]


def test_draft_runs_keep_the_same_product_shot_from_two_sides():
    """Спереди и сзади один товар похож слабо — спасает прочитанная марка."""
    runs = draft_runs([1.0, 0.80, 0.80], ["Lactel", "Lacte", "Lactel"], ["1 l", "1 l", ""])
    assert runs == [0, 0, 0]


def test_draft_runs_split_two_similar_bottles_when_brand_and_size_both_differ():
    """Две соседние бутылки воды по виду похожи — выручает то, что и марка, и объём разные."""
    runs = draft_runs([1.0, 0.80], ["Hydrolife", "Santal"], ["0.5 l", "1.5 l"])
    assert runs == [0, 1]


def test_draft_runs_do_not_split_on_the_brand_alone():
    """Одной непохожей марки мало: большая модель читает надпись с ошибками, и подходы рассыпались бы."""
    runs = draft_runs([1.0, 0.80], ["Hydrolife", "Santal"], ["0.5 l", "0.5 l"])
    assert runs == [0, 0]


def test_draft_runs_do_not_split_on_the_size_alone():
    runs = draft_runs([1.0, 0.80], ["Fanta", "Fanta"], ["1,5 л", "2 л"])
    assert runs == [0, 0]


def test_draft_runs_never_split_on_frames_that_look_the_same():
    """Выше «точно тот же» разрезов нет вовсе, что бы ни прочиталось на упаковке."""
    assert draft_runs([1.0, 0.95], ["Fanta", "Pepsi"], ["1 l", "2 l"]) == [0, 0]


def test_draft_runs_of_nothing_is_empty():
    assert draft_runs([], [], []) == []


# ------------------------------------------------------------------ мелочи для листов


def test_ranges_writes_frame_numbers_the_way_a_person_reads_them():
    assert ranges([1, 2, 3, 7, 8]) == "1-3, 7-8"
    assert ranges([5]) == "5"
    assert ranges([]) == ""


def test_pick_evenly_takes_the_first_the_last_and_the_middle():
    assert pick_evenly(["a", "b", "c"], 5) == ["a", "b", "c"]
    picked = pick_evenly(list("abcdefghij"), 3)
    assert picked[0] == "a" and picked[-1] == "j" and len(picked) == 3
