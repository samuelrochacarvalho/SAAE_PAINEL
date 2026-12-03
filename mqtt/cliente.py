"""Cliente MQTT do painel SAAE. Não envia comandos de acionamento."""
import logging
from logging.handlers import RotatingFileHandler
import time
from pathlib import Path
from Adafruit_IO import MQTTClient
from config import USUARIO, CHAVE
from banco import inicializar_banco, salvar_dado, registrar_evento_funcionamento

FEEDS = ("estacao-heartbeat", "bombacorrego", "estadorele", "nivelalta",
         "nivelquadrada", "sirene", "statussirene")
LOG_DIR = Path(__file__).resolve().parent.parent / "logs"
LOG_DIR.mkdir(parents=True, exist_ok=True)
logger = logging.getLogger("saae.mqtt")
logger.setLevel(logging.INFO)
logger.propagate = False
if not logger.handlers:
    handler = RotatingFileHandler(LOG_DIR / "mqtt.log", maxBytes=2_000_000,
                                  backupCount=3, encoding="utf-8")
    handler.setFormatter(logging.Formatter("%(asctime)s %(levelname)s %(message)s"))
    logger.addHandler(handler)


# Valores recebidos inicialmente servem apenas como referência, não como eventos.
# Reiniciamos esta referência a cada reconexão.
ultimo_valor = {}


def normalizar(feed, valor):
    bruto = str(valor).strip()
    if feed == "bombacorrego":
        return bruto.upper()
    if feed == "estadorele":
        return bruto.lower()
    if feed in ("nivelalta", "nivelquadrada"):
        try:
            return float(bruto.replace(",", "."))
        except ValueError:
            return None
    return bruto


def conectado(cliente):
    ultimo_valor.clear()
    logger.info("Conectado ao Adafruit IO; restaurando assinaturas")
    for feed in FEEDS:
        try:
            cliente.subscribe(feed)
            logger.info("Assinado: %s", feed)
        except Exception:
            logger.exception("Falha ao assinar %s", feed)
    # Solicitar os estados retidos dos dispositivos, sem criar um heartbeat novo.
    # /get é apenas consulta; NUNCA publicar nos feeds de comando aqui.
    for feed in FEEDS:
        if feed == "estacao-heartbeat":
            continue
        try:
            cliente.publish(feed + "/get", "")
            logger.info("Consulta de estado solicitada: %s", feed)
        except Exception:
            logger.exception("Falha na consulta de %s", feed)


def desconectado(cliente):
    logger.warning("Cliente MQTT desconectado")


def mensagem(cliente, feed_id, payload):
    if feed_id not in FEEDS:
        return
    try:
        valor = normalizar(feed_id, payload)
        primeira_observacao = feed_id not in ultimo_valor
        anterior = ultimo_valor.get(feed_id)

        # Heartbeat precisa continuar sendo tratado como evento MQTT atual.
        # Para outros feeds, o primeiro retorno após /get NÃO é uma transição.
        origem = "INICIALIZACAO" if primeira_observacao and feed_id != "estacao-heartbeat" else "MQTT"
        salvar_dado(feed_id, payload, origem)
        ultimo_valor[feed_id] = valor

        if primeira_observacao or valor == anterior:
            return

        if feed_id == "bombacorrego" and valor == "HIGH":
            registrar_evento_funcionamento("primeiro_high", "HIGH")
            # Estado conhecido no momento do primeiro comando HIGH.
            rele = ultimo_valor.get("estadorele")
            estado_inicial = rele if rele in ("ligado", "desligado") else "desconhecido"
            registrar_evento_funcionamento("rele_estado", estado_inicial)
        elif feed_id == "estadorele" and valor in ("ligado", "desligado"):
            registrar_evento_funcionamento("rele_estado", valor)
        elif feed_id == "nivelalta" and valor is not None and valor >= 100 and anterior is not None and anterior < 100:
            registrar_evento_funcionamento("primeiro_alta_100", "100")
        elif feed_id == "nivelquadrada" and valor is not None and valor >= 100 and anterior is not None and anterior < 100:
            registrar_evento_funcionamento("primeiro_quadrada_100", "100")
    except Exception:
        logger.exception("Erro ao gravar feed %s", feed_id)


def main():
    inicializar_banco()
    espera = 3
    while True:
        cliente = None
        try:
            logger.info("Iniciando conexão MQTT")
            cliente = MQTTClient(USUARIO, CHAVE)
            cliente.on_connect = conectado
            cliente.on_disconnect = desconectado
            cliente.on_message = mensagem
            cliente.connect()
            espera = 3
            cliente.loop_blocking()
            logger.warning("Loop MQTT terminou inesperadamente")
        except (KeyboardInterrupt, SystemExit):
            logger.info("Encerramento solicitado")
            raise
        except Exception:
            logger.exception("Erro no cliente MQTT; tentando recuperar")
        finally:
            if cliente is not None:
                try:
                    cliente.disconnect()
                except Exception:
                    pass
        logger.warning("Nova tentativa MQTT em %s segundos", espera)
        time.sleep(espera)
        espera = min(espera * 2, 60)


if __name__ == "__main__":
    main()
