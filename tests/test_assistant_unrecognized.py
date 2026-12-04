"""«Почему программа не узнаёт товары?» и «Какие товары плохо узнаются?» на 4 языках: отвечает программа по сканам
покупателей (assistant.unrecognized_days, assistant_tools.scans_answer), а вопросы о другом по-прежнему идут модели
(замеры 2026-11-30 и 2026-12-04: вторую формулировку модель отвечала по-русски на узбекские вопросы)."""
from __future__ import annotations

from datetime import timedelta

import pytest

pytest.importorskip("fastapi")

from app.core.security import CurrentUser, Role, utcnow  # noqa: E402
from app.db.models import Product, ScanEventORM  # noqa: E402
from app.services import assistant as A  # noqa: E402
from app.services import assistant_tools as T  # noqa: E402
from tests.test_assistant import OWNER, SETTINGS, FakeModel, _ask, _session_factory  # noqa: E402,F401 — Session

QUESTIONS = {
    "ru": ("Почему программа не узнаёт товары?", "почему товары не распознаются", "Почему некоторые товары не узнаются?",
           "Почему приложение не может распознать товары?", "Почему товары распознаются плохо?",
           "Почему камера не узнаёт товары", "Почему программа не узнаёт товар?", "Почему товары не узнаются покупателям?",
           "Какие товары плохо узнаются?", "какие товары плохо распознаются"),
    "uz": ("Nega dastur tovarlarni tanimayapti?", "Nega tovarlar tanilmayapti?", "Nimaga tovarlar yomon taniladi?",
           "Nima uchun dastur mahsulotlarni tanimaydi?", "Nega dastur baʼzi mahsulotlarni taniy olmayapti?",
           "Nega dastur mahsulotlarni yaxshi tanimayapti?", "Qaysi tovarlar yomon taniladi?",
           "Qaysi mahsulotlar tanilmaydi?"),
    "uz-Cyrl": ("Нега дастур товарларни танимаяпти?", "Нима учун маҳсулотлар танилмаяпти?", "Нега товарлар ёмон танилади?",
                "Нега дастур маҳсулотларни таний олмаяпти", "Нимага дастур товарни танимаяпти?", "Қайси товарлар ёмон танилади?", "Қайси маҳсулотлар танилмаяпти?"),
    "en": ("Why doesn't the program recognize products?", "Why doesn’t the app recognise items",
           "Why are products not being recognized?", "Why can't the app recognize some products?",
           "Why are products recognized so poorly?", "Which products are poorly recognized?",
           "What products are not recognized?"),
}
# Назван товар, бренд, категория или «этот»; другой вопрос; просьба изменить; не узнаёт не программа, а люди.
OTHER = (
    "Почему программа не узнаёт Pepsi?", "Почему не узнаёт кока-колу?", "Почему программа не узнаёт напитки?",
    "Почему программа не узнаёт эти товары?", "Почему программа не узнаёт товары Coca-Cola?",
    "Почему программа не узнаёт товары без фото?", "Почему программа узнаёт не те товары?",
    "Почему программа не узнаёт товар 4780001?", "Почему программа не узнаёт товары 12?",
    "Почему программа хорошо узнаёт товары?", "Почему у товаров нет фото?", "Почему покупатели не узнают товары?",
    "что плохо распознаётся за неделю", "Программа не узнаёт товары", "Что ищут покупатели?",
    "Какие товары плохо узнаются без фото?", "Какие напитки плохо узнаются?", "Какие товары узнаются хорошо?",
    "Какие товары без фото?", "Почему программа не узнаёт товары? Убери их в архив", "Почему программа не узнаёт новые товары?",
    "Nega olma mahsulotlarini tanimayapti?", "Nega kungaboqar mahsulotlari tanilmayapti?", "Нега олма товарлари танилмаяпти?",
    "Nega dastur Pepsini tanimayapti?", "Nega dastur ichimliklarni tanimayapti?", "Nega dastur bu tovarni tanimayapti?",
    "Nega tovarlar yaxshi taniladi?", "Qaysi tovarlar yaxshi taniladi?", "Nega xaridorlar tovarlarni tanimaydi?",
    "Qaysi tovarlar yomon taniladi, hammasini oʻchiring", "Qaysi ichimliklar yomon taniladi?",
    "Xaridorlar nima qidiradi?", "Rasmsiz tovarlar qaysilar?", "Nega tovarlar tanilmayapti, hammasini oʻchiring",
    "Нега дастур Пепсини танимаяпти?", "Нега дастур бу товарни танимаяпти?", "Қайси товарлар яхши танилади?",
    "Нега товарларнинг нархи йўқ?", "Нега дастур товарларни танимаяпти, ҳаммасини ўчиринг",
    "Why doesn't the program recognize Pepsi?", "Why doesn't the program recognize this product?",
    "Why doesn't the program recognize drinks?", "Why does the program recognize products well?",
    "Why don't customers recognize our products?", "What do customers search for?",
    "Which products without photos are poorly recognized?", "Which drinks are poorly recognized?",
    "Why doesn't the program recognize products? Delete them",
)
TITLES = {      # первая строка (за 30 дней 5 сканов), «узнаются плохо», «в каталоге нет», совет, «без названия»
    "ru": ("Сканов за 30 дн.: 5.", "Узнаются плохо — товаров: 1", "Сканировали, а в каталоге нет: 2", "нет фото",
           "без названия (Напиток)"),
    "uz": ("30 kunda skanlar: 5.", "Yomon taniladi — tovarlar: 1", "Skanerlashdi, lekin katalogda yoʻq: 2", "surati yoʻq",
           "nomsiz (Ichimlik)"),
    "uz-Cyrl": ("30 кунда сканлар: 5.", "Ёмон танилади — товарлар: 1", "Сканерлашди, лекин каталогда йўқ: 2", "сурати йўқ",
                "номсиз (Ичимлик)"),
    "en": ("Scans in 30 days: 5.", "Recognized poorly — products: 1", "Scanned but not in the catalog: 2", "no photos",
           "no name ("),
}
NOT_STARTED = {"ru": "Сканов покупателей ещё нет", "uz": "Xaridorlar skanlari hali yoʻq",
               "uz-Cyrl": "Харидорлар сканлари ҳали йўқ", "en": "No customer scans yet"}
NONE = {"ru": ("за 7 дн.: 0", "покупатели ничего не сканировали"), "uz": ("7 kunda skanlar: 0", "hech narsa skanerlamadi"),
        "uz-Cyrl": ("7 кунда сканлар: 0", "ҳеч нарса сканерламади"), "en": ("in 7 days: 0", "scanned nothing")}


def said(*texts):
    return [{"role": "user", "content": t} for t in texts]


def scan(db, status, sku=None, days=1, name=None, kind=None):
    pid = db.query(Product).filter(Product.sku == sku).one().id if sku else None
    db.add(ScanEventORM(at=utcnow() - timedelta(days=days), status=status, product_id=pid, guess_name=name, guess_kind=kind))


@pytest.mark.parametrize("lang, question", [(lang, q) for lang, qs in QUESTIONS.items() for q in qs])
def test_the_program_answers_from_the_scans_in_the_owners_language(Session, lang, question):
    with Session() as db:
        for status, sku, name, kind in (("uncertain", "COLA", None, None), ("uncertain", "COLA", None, None),
                                        ("matched", "BREAD", None, None), ("not_in_catalog", None, "Pepsi 1 л", None),
                                        ("not_in_catalog", None, None, "drink")):
            scan(db, status, sku, name=name, kind=kind)
        scan(db, "uncertain", "COLA2", days=40)                    # вне 30 дней
        db.commit()
    model = FakeModel()                                            # модель не нужна
    reply = _ask(Session, model, question, lang=lang)
    assert model.calls == [] and reply.tools == [{"name": "scan_problems", "ok": True}] and reply.proposal is None
    line, weak, missing, tip, no_name = TITLES[lang]
    blocks = reply.text.split("\n\n")
    assert blocks[0].startswith(line) and [b.split("\n")[0] for b in blocks[1:]] == [weak, missing]
    assert "COLA" in blocks[1] and tip in blocks[1] and "COLA2" not in reply.text and "BREAD" not in reply.text
    assert "Pepsi 1 л" in blocks[2] and no_name in blocks[2] and "{" not in reply.text


@pytest.mark.parametrize("lang", list(QUESTIONS))
def test_without_scans_the_answer_says_so_and_invents_no_reason(Session, lang):
    question = QUESTIONS[lang][0]
    reply = _ask(Session, FakeModel(), question, lang=lang)
    assert reply.text.startswith(NOT_STARTED[lang]) and "\n" not in reply.text      # ни причин, ни советов
    assert reply.tools == [{"name": "scan_problems", "ok": True}]
    with Session() as db:
        scan(db, "uncertain", "COLA", days=20)                     # скан был, но раньше
        db.commit()
        text = T.scans_answer(db, 7, lang)
        assert all(part in text for part in NONE[lang]) and "COLA" not in text and len(text.split("\n\n")) == 2
        assert "COLA" in T.scans_answer(db, 30, lang)


def test_good_scans_and_unclear_photos_are_told_as_on_the_page(Session):
    with Session() as db:
        scan(db, "matched", "BREAD")
        db.commit()
        assert "Товары каталога узнаются хорошо" in T.scans_answer(db, 30, "ru")
        for _ in range(2):
            scan(db, "unknown")
        db.commit()
        text = T.scans_answer(db, 30, "ru")
        assert "Много сканов не поняли совсем" in text and "не понял, что на фото, — 2" in text


def test_only_sure_unknown_photos_do_not_say_that_all_is_good(Session):
    with Session() as db:
        scan(db, "unknown")
        db.commit()
        text = T.scans_answer(db, 30, "ru")
        assert "узнаются хорошо" not in text and "Много сканов не поняли совсем" in text


def test_the_owner_may_name_the_period():
    for q, days in (("Почему программа не узнаёт товары за неделю?", 7), ("Почему не узнаются товары за последние 10 дней?", 10),
                    ("Nega dastur 2 haftada tovarlarni tanimadi?", 14), ("Нега дастур 10 кунда товарларни танимади?", 10),
                    ("Why did the program fail to recognize items this week?", 7), (QUESTIONS["ru"][0], 30)):
        assert A.unrecognized_days(said(q)) == days, q


@pytest.mark.parametrize("question", OTHER)
def test_other_questions_and_requests_are_not_taken(question):
    assert A.unrecognized_days(said(question)) is None


def test_a_named_product_question_still_goes_to_the_model(Session):
    for question, lang in (("Почему программа не узнаёт Pepsi?", "ru"), ("Nega dastur Pepsini tanimayapti?", "uz"),
                           ("Нега дастур Пепсини танимаяпти?", "uz-Cyrl"), ("Why doesn't the program recognize Pepsi?", "en")):
        model = FakeModel({"tool": "", "text": "Pepsi."})
        assert _ask(Session, model, question, lang=lang).text == "Pepsi." and len(model.calls) == 1, question


def test_one_product_after_a_talk_about_it_is_that_product():
    one, many = "Почему программа не узнаёт товар?", "Почему программа не узнаёт товары?"
    assert A.unrecognized_days(said(one)) == 30
    assert A.unrecognized_days(said("Есть у нас Pepsi?", one)) is None
    assert A.unrecognized_days(said("Есть у нас Pepsi?", many)) == 30
    assert A.unrecognized_days(said("Pepsi bormi?", "Nega dastur tovarni tanimayapti?")) is None


def test_scans_are_shown_only_to_those_who_may_read_them(Session):
    """Права — как у scan_problems (CATALOG_READ): без них готового ответа нет."""
    agent = CurrentUser(id="u2", username="agent", role=Role.CAMERA_AGENT)
    assert "scan_problems" in {t.name for t in T.allowed_tools(OWNER)}
    assert "scan_problems" not in {t.name for t in T.allowed_tools(agent)}
    with Session() as db:
        scan(db, "uncertain", "COLA")
        db.commit()
        for lang, questions in QUESTIONS.items():
            model = FakeModel({"tool": "", "text": "—"})
            reply = A.chat(db, agent, said(questions[0]), lang, SETTINGS, http_post=model)
            assert len(model.calls) == 1 and reply.tools == [] and "COLA" not in reply.text
