from app.recorte import LIMITE_DURO, estimar_tokens, recortar_log


def test_log_chico_no_se_toca():
    assert recortar_log("a\nb\n", "prompt") == ("a\nb\n", False)


def test_conserva_las_lineas_mas_nuevas_y_no_supera_el_limite():
    log = "".join(f"linea {i}\n" for i in range(50_000))
    corto, recortado = recortar_log(log, "p" * 3000, limite=10_000)
    assert recortado and corto.endswith("linea 49999\n") and corto.startswith("linea ")
    assert estimar_tokens("p" * 3000) + estimar_tokens(corto) <= 10_000


def test_el_limite_nunca_pasa_de_100000():
    log = "z" * 1_000_000
    corto, recortado = recortar_log(log, "", limite=10**9)
    assert recortado and estimar_tokens(corto) <= LIMITE_DURO


def test_una_linea_gigante_se_queda_con_su_final():
    corto, recortado = recortar_log("A" * 100_000 + "FIN", "", limite=5_000)
    assert recortado and corto.endswith("FIN") and estimar_tokens(corto) <= 5_000
