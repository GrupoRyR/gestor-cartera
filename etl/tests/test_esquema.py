"""Pruebas del contrato de lotes (esquema.py) y de sus consultas SQL."""
from __future__ import annotations

import re
import unittest
from pathlib import Path

import esquema
from esquema import ENTERO, NUMERO, TASA, TEXTO, Columna, Lote

QUERIES_DIR = Path(esquema.__file__).resolve().parent / "queries"
ALIAS = re.compile(r'\bAS\s+"([^"]+)"', re.IGNORECASE)
VENTANA = "ADD_DAYS(CURRENT_DATE, -6 - DAYOFMONTH(CURRENT_DATE))"

# Contrato acordado con Laravel (Ingesta): columnas, obligatorias, llave y si
# admite 0 filas. Si cambia aqui, cambia tambien en app/Modules/Ingesta.
CONTRATO = {
    "contactos": (
        10, {"codigo_sn", "principal", "activo"}, ("codigo_sn", "contacto_id"), False,
    ),
    "ventas": (
        34,
        {"tipo_objeto", "doc_entry", "numero_documento", "linea", "clase_documento",
         "estado_documento", "fecha_documento", "fecha_contabilizacion", "slp_code",
         "codigo_cliente", "cantidad", "total"},
        ("tipo_objeto", "doc_entry", "linea"),
        True,
    ),
    "recaudos": (
        25,
        {"doc_entry_pago", "numero_pago", "linea", "fecha_pago", "estado_pago",
         "tipo_documento", "doc_entry_factura", "codigo_cliente", "slp_code",
         "valor_aplicado", "valor_pagado_sin_iva"},
        ("doc_entry_pago", "linea"),
        True,
    ),
    "cruces": (
        21,
        {"numero_cruce", "linea", "fecha_cruce", "tipo_cruce", "tipo_conciliacion",
         "estado", "codigo_cliente", "doc_entry_factura", "slp_code_factura",
         "valor_compensado", "valor_compensado_sin_iva"},
        ("numero_cruce", "linea"),
        True,
    ),
    "maestro_clientes": (
        10, {"codigo_cliente", "slp_code", "estado"}, ("codigo_cliente",), False,
    ),
    "maestro_vendedores": (
        7, {"slp_code", "nombre", "estado"}, ("slp_code",), False,
    ),
}


def _sql(lote: Lote) -> str:
    return (QUERIES_DIR / lote.consulta).read_text(encoding="utf-8")


def _sin_comentarios(sql: str) -> str:
    return re.sub(r"--[^\n]*", "", sql)


class LotesTest(unittest.TestCase):
    def test_la_llave_de_cada_lote_coincide_con_su_nombre(self):
        for nombre, lote in esquema.LOTES.items():
            with self.subTest(lote=nombre):
                self.assertIsInstance(lote, Lote)
                self.assertEqual(lote.nombre, nombre)
                self.assertTrue(lote.consulta.endswith(".sql"))

    def test_los_nombres_pg_son_unicos_en_cada_lote(self):
        for nombre, lote in esquema.LOTES.items():
            with self.subTest(lote=nombre):
                nombres = [c.pg for c in lote.columnas]
                self.assertEqual(len(nombres), len(set(nombres)))
                alias = [c.hana for c in lote.columnas]
                self.assertEqual(len(alias), len(set(alias)))

    def test_la_llave_natural_usa_columnas_del_lote(self):
        for nombre, lote in esquema.LOTES.items():
            with self.subTest(lote=nombre):
                nombres = {c.pg for c in lote.columnas}
                for campo in lote.llave:
                    self.assertIn(campo, nombres)

    def test_los_tipos_son_los_del_protocolo(self):
        validos = {esquema.TEXTO, esquema.ENTERO, esquema.NUMERO, esquema.TASA, esquema.FECHA}
        for nombre, lote in esquema.LOTES.items():
            for columna in lote.columnas:
                with self.subTest(lote=nombre, columna=columna.pg):
                    self.assertIn(columna.tipo, validos)

    def test_obligatorias_de_cartera_y_asesores(self):
        def obligatorias(lote: str) -> set[str]:
            return {c.pg for c in esquema.LOTES[lote].columnas if c.requerida}

        self.assertEqual(
            obligatorias("cartera"),
            {"codigo_sn", "documento", "fecha_vencimiento", "dias", "saldo"},
        )
        self.assertEqual(obligatorias("asesores"), {"slp_code", "nombre"})
        self.assertEqual(esquema.LOTES["asesores"].llave, ("slp_code",))
        self.assertEqual(esquema.LOTES["cartera"].llave, ())
        self.assertFalse(esquema.LOTES["cartera"].permite_vacio)

    def test_cartera_conserva_sus_38_columnas(self):
        self.assertEqual(len(esquema.CARTERA), 38)
        self.assertEqual(esquema.CARTERA[0].pg, "slp_code")
        self.assertEqual(esquema.CARTERA[-1].pg, "rango")

    def test_lotes_nuevos_cumplen_el_contrato_con_laravel(self):
        self.assertEqual(
            set(esquema.LOTES), {"cartera", "asesores", *CONTRATO},
        )
        for nombre, (columnas, obligatorias, llave, vacio) in CONTRATO.items():
            lote = esquema.LOTES[nombre]
            with self.subTest(lote=nombre):
                self.assertEqual(len(lote.columnas), columnas)
                self.assertEqual({c.pg for c in lote.columnas if c.requerida}, obligatorias)
                self.assertEqual(lote.llave, llave)
                self.assertEqual(lote.permite_vacio, vacio)
        self.assertEqual(esquema.LOTES["contactos"].consulta, "contactos_clientes.sql")


class ConsultasTest(unittest.TestCase):
    def test_cada_lote_tiene_su_archivo_sql(self):
        for nombre, lote in esquema.LOTES.items():
            with self.subTest(lote=nombre):
                self.assertTrue((QUERIES_DIR / lote.consulta).is_file())

    def test_cada_alias_del_esquema_sale_en_su_consulta(self):
        for nombre, lote in esquema.LOTES.items():
            alias = set(ALIAS.findall(_sql(lote)))
            for columna in lote.columnas:
                with self.subTest(lote=nombre, alias=columna.hana):
                    self.assertIn(columna.hana, alias)

    def test_las_consultas_corren_tal_cual_en_el_query_manager(self):
        for nombre, lote in esquema.LOTES.items():
            sql = _sin_comentarios(_sql(lote))
            with self.subTest(lote=nombre):
                self.assertNotIn("?", sql)               # sin parametros
                self.assertNotRegex(sql, r"(?im)^\s*WITH\b")  # sin CTE
                self.assertNotIn('"SEGUREX".', sql)      # sin prefijo de esquema

    def test_los_movimientos_usan_la_ventana_del_mes_mas_siete_dias(self):
        for nombre in ("ventas", "recaudos", "cruces"):
            sql = _sin_comentarios(_sql(esquema.LOTES[nombre]))
            with self.subTest(lote=nombre):
                self.assertIn(VENTANA, sql)
                self.assertIn("<= CURRENT_DATE", sql)

    def test_los_recaudos_dicen_cuando_se_creo_el_pago(self):
        # Core resta de la foto del cierre solo los pagos creados despues de
        # ella; sin estas columnas los guarda sin hora y no los resta.
        columnas = {c.pg: c for c in esquema.RECAUDOS}
        self.assertEqual(
            [c.pg for c in esquema.RECAUDOS[-2:]], ["fecha_creacion", "hora_creacion"],
        )
        self.assertEqual(columnas["fecha_creacion"].tipo, esquema.FECHA)
        self.assertEqual(columnas["hora_creacion"].tipo, ENTERO)
        self.assertFalse(columnas["fecha_creacion"].requerida)
        self.assertFalse(columnas["hora_creacion"].requerida)
        codigo = _codigo("recaudos")
        self.assertIn('T0."CreateDate" AS "Fecha creación"', codigo)
        self.assertIn('T0."CreateTS" AS "Hora creación"', codigo)

    def test_las_consultas_nuevas_marcan_lo_que_falta_validar(self):
        for nombre in CONTRATO:
            with self.subTest(lote=nombre):
                self.assertIn("VALIDAR CON DATOS REALES", _sql(esquema.LOTES[nombre]))


def _codigo(nombre: str) -> str:
    """SQL de un lote sin comentarios y con los espacios normalizados."""
    return " ".join(_sin_comentarios(_sql(esquema.LOTES[nombre])).split())


class DecisionesConfirmadasTest(unittest.TestCase):
    """Reglas que Miguel confirmo contra SAP; si cambian, cambia la prueba."""

    def test_el_canal_es_el_grupo_del_cliente(self):
        self.assertIn('"OCRG" T7 ON T7."GroupCode" = T2."GroupCode"', _codigo("ventas"))
        self.assertIn('T7."GroupName" AS "Canal"', _codigo("ventas"))
        self.assertIn('"OCRG" T2 ON T2."GroupCode" = T0."GroupCode"',
                      _codigo("maestro_clientes"))
        self.assertIn('T2."GroupName" AS "Canal"', _codigo("maestro_clientes"))

    def test_el_id_del_pedido_de_la_app_sale_de_la_factura(self):
        self.assertIn('T0."U_SGX_IdPedidoApp"', _codigo("ventas"))
        self.assertEqual(_sql(esquema.LOTES["ventas"]).count("@id_pedido_app"), 1)
        self.assertIn('X."IdPedidoApp" AS "Id pedido app"', _codigo("ventas"))

    def test_las_lineas_solo_impuesto_no_suman_venta(self):
        sql = _codigo("ventas")
        # Las dos ramas (factura y nota credito) traen la marca de la linea.
        self.assertEqual(sql.count('T1."TaxOnly"'), 2)
        self.assertIn(
            "CASE WHEN X.\"TaxOnly\" = 'Y' THEN 0 ELSE ROUND(IFNULL(X.\"LineTotal\", 0) "
            "* (1 - IFNULL(X.\"DiscPrcnt\", 0) / 100), 2) * X.\"Signo\" END AS \"Total\"",
            sql,
        )
        # El costo tambien va en 0, para que el margen cuadre con SAP.
        self.assertIn(
            "CASE WHEN X.\"TaxOnly\" = 'Y' THEN 0 ELSE ROUND(X.\"StockPrice\", 2) END "
            "AS \"Costo unitario\"", sql)
        self.assertIn(
            "CASE WHEN X.\"TaxOnly\" = 'Y' THEN 0 ELSE ROUND(X.\"StockPrice\" "
            "* X.\"Quantity\", 2) * X.\"Signo\" END AS \"Costo total\"", sql)
        # La linea se conserva y el IVA no se toca.
        self.assertIn('ROUND(X."VatSum", 2) * X."Signo" AS "IVA"', sql)
        self.assertIn('IFNULL(X."Quantity", 0) * X."Signo" AS "Cantidad"', sql)

    def test_la_ventana_de_ventas_va_por_la_fecha_de_la_factura(self):
        sql = _codigo("ventas")
        self.assertEqual(sql.count(f'T0."DocDate" >= {VENTANA}'), 2)
        self.assertNotIn('T0."TaxDate" >=', sql)
        self.assertIn('X."TaxDate" AS "Fecha documento"', sql)
        self.assertIn('X."DocDate" AS "Fecha contabilización"', sql)

    def test_los_cruces_son_solo_anticipos_y_cliente_proveedor(self):
        sql = _codigo("cruces")
        self.assertNotIn("'otro'", sql)
        self.assertIn('AND (T4."TienePago" = 1 OR T4."TieneProveedor" = 1)', sql)

    def test_la_zona_del_vendedor_queda_en_null(self):
        self.assertIn('CAST(NULL AS NVARCHAR(100)) AS "Zona"', _codigo("maestro_vendedores"))


class ColumnaTest(unittest.TestCase):
    def test_la_forma_posicional_sigue_valiendo(self):
        columna = Columna("Saldo", "saldo", NUMERO)
        self.assertFalse(columna.requerida)
        self.assertTrue(Columna("Saldo", "saldo", NUMERO, requerida=True).requerida)

    def test_ddl_usa_el_tipo_postgres(self):
        sql = esquema.ddl("prueba", [Columna("TRM", "trm", TASA), Columna("N", "n", ENTERO)])
        self.assertIn('"trm" numeric(19,6)', sql)
        self.assertIn('"n" integer', sql)

    def test_indices_falla_si_falta_una_columna(self):
        destino = [Columna("A", "a", TEXTO), Columna("B", "b", TEXTO)]
        self.assertEqual(esquema.indices(["B", "X", "A"], destino), [2, 0])
        with self.assertRaises(esquema.ColumnasInesperadas):
            esquema.indices(["A"], destino)


if __name__ == "__main__":
    unittest.main()
