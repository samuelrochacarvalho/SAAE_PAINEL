
import sqlite3
from pathlib import Path
from datetime import datetime
from zoneinfo import ZoneInfo, ZoneInfoNotFoundError
from datetime import timezone, timedelta

try:
    FUSO = ZoneInfo("America/Sao_Paulo")
except ZoneInfoNotFoundError:
    # Windows sem pacote tzdata: Brasília permanece UTC-03 atualmente.
    FUSO = timezone(timedelta(hours=-3))

BASE_DIR = Path(__file__).resolve().parent.parent
CAMINHO_BANCO = BASE_DIR / "dados" / "saae.db"

FEEDS = [
    "estacao-heartbeat",
    "bombacorrego",
    "estadorele",
    "nivelalta",
    "nivelquadrada",
    "sirene",
    "statussirene"
]

# Nome da tabela correspondente a cada feed
TABELAS = {
    "estacao-heartbeat": "estacao_heartbeat",
    "bombacorrego": "bombacorrego",
    "estadorele": "estadorele",
    "nivelalta": "nivelalta",
    "nivelquadrada": "nivelquadrada",
    "sirene": "sirene",
    "statussirene": "statussirene"
}


def conectar():
    CAMINHO_BANCO.parent.mkdir(
        parents=True,
        exist_ok=True
    )

    return sqlite3.connect(CAMINHO_BANCO, timeout=10)


def inicializar_banco():
    with conectar() as conn:
        for tabela in TABELAS.values():
            conn.execute(f"""
                CREATE TABLE IF NOT EXISTS {tabela} (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    valor TEXT NOT NULL,
                    data_hora TEXT NOT NULL,
                    origem TEXT NOT NULL
                )
            """)
        conn.execute("""
            CREATE TABLE IF NOT EXISTS funcionamento_eventos (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                dia TEXT NOT NULL,
                tipo TEXT NOT NULL,
                valor TEXT NOT NULL,
                data_hora TEXT NOT NULL,
                timestamp INTEGER NOT NULL
            )
        """)
        conn.execute("""
            CREATE UNIQUE INDEX IF NOT EXISTS unicos_funcionamento_dia
            ON funcionamento_eventos(dia, tipo)
            WHERE tipo IN ('primeiro_high', 'primeiro_alta_100', 'primeiro_quadrada_100')
        """)
        conn.execute("CREATE INDEX IF NOT EXISTS idx_funcionamento_dia ON funcionamento_eventos(dia, timestamp, id)")


def registrar_evento_funcionamento(tipo, valor=""):
    """Registra transição observada, nunca uma resposta /get inicial."""
    agora = datetime.now(FUSO)
    with conectar() as conn:
        conn.execute("""
            INSERT OR IGNORE INTO funcionamento_eventos
                (dia, tipo, valor, data_hora, timestamp)
            VALUES (?, ?, ?, ?, ?)
        """, (agora.date().isoformat(), tipo, str(valor),
              agora.isoformat(timespec="seconds"), int(agora.timestamp())))


def salvar_dado(feed, valor, origem="MQTT"):
    if feed not in TABELAS:
        return

    if origem not in ("MQTT", "INICIALIZACAO"):
        raise ValueError("Origem inválida")

    tabela = TABELAS[feed]

    data_hora = datetime.now().astimezone().isoformat(
        timespec="seconds"
    )

    with conectar() as conn:
        conn.execute(
            f"""
            INSERT INTO {tabela}
                (valor, data_hora, origem)
            VALUES (?, ?, ?)
            """,
            (str(valor), data_hora, origem)
        )


if __name__ == "__main__":
    inicializar_banco()
    print("Banco SQLite inicializado com sucesso!")
    print("Local:", CAMINHO_BANCO)
