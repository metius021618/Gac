#!/usr/bin/env python3
"""
Siembra reglas Disney+ de asuntos especiales (idempotente).

Mismo asunto que el OTP de login; el cuerpo «verifica el correo MyDisney»
cubre login OTP, cambio de correo y cambio de contraseña (plantilla única
de MyDisney). Se guarda como especial_leer (solo viewers / clave maestra).

Uso: python3 scripts/seed_asuntos_especiales_disney.py
"""
import os
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, ROOT)
os.chdir(ROOT)

from cron.database import Database

# (subject_line, body_match)
RULES = [
    (
        "Tu código de acceso único para Disney+",
        "verifiques la dirección de correo electrónico asociada a tu cuenta de MyDisney",
    ),
    (
        "Tu código de acceso único para MyDisney",
        "verifiques la dirección de correo electrónico asociada a tu cuenta de MyDisney",
    ),
    (
        "Tu clave de un solo uso para Disney+",
        "verifiques la dirección de correo electrónico asociada a tu cuenta de MyDisney",
    ),
    (
        "Your one-time passcode for Disney+",
        "verify the email address associated with your MyDisney account",
    ),
    (
        "Seu código de acesso único para o Disney+",
        "verificar o endereço de e-mail associado à sua conta MyDisney",
    ),
]

# Usuarios que ya ven el especial Netflix «Tu código de verificación»
COPY_VIEWERS_FROM_SUBJECT = "Tu código de verificación"
EXTRA_VIEWERS = ("PERINON",)


def main():
    db = Database.get_connection()
    cur = db.cursor()
    cur.execute("SELECT id FROM platforms WHERE LOWER(name)='disney' LIMIT 1")
    row = cur.fetchone()
    if not row:
        print("FAIL: plataforma disney no encontrada")
        sys.exit(1)
    platform_id = row[0] if not isinstance(row, dict) else row["id"]

    # Viewers a copiar
    cur.execute(
        """
        SELECT DISTINCT v.username
        FROM email_subject_viewers v
        INNER JOIN email_subjects es ON es.id = v.email_subject_id
        WHERE es.subject_line = %s AND es.category = 'especial_leer' AND es.active = 1
        """,
        (COPY_VIEWERS_FROM_SUBJECT,),
    )
    viewers = { (r[0] if not isinstance(r, dict) else r["username"]).strip() for r in cur.fetchall() }
    viewers.update(EXTRA_VIEWERS)
    viewers = sorted(u for u in viewers if u)
    print("viewers:", viewers)

    inserted_ids = []
    for subject, body_match in RULES:
        cur.execute(
            """
            SELECT id FROM email_subjects
            WHERE platform_id=%s AND category='especial_leer' AND active=1
              AND subject_line=%s AND body_match=%s
            LIMIT 1
            """,
            (platform_id, subject, body_match),
        )
        existing = cur.fetchone()
        if existing:
            sid = existing[0] if not isinstance(existing, dict) else existing["id"]
            print("SKIP exists:", subject, "id=", sid)
            inserted_ids.append(sid)
            continue
        cur.execute(
            """
            INSERT INTO email_subjects
              (platform_id, subject_line, category, body_match, special_action, active)
            VALUES (%s, %s, 'especial_leer', %s, 'leer', 1)
            """,
            (platform_id, subject, body_match),
        )
        sid = cur.lastrowid
        print("INSERT especial_leer id=", sid, subject)
        inserted_ids.append(sid)

    # Autorizar viewers en cada regla Disney
    for sid in inserted_ids:
        for username in viewers:
            cur.execute(
                """
                INSERT IGNORE INTO email_subject_viewers (email_subject_id, username)
                VALUES (%s, %s)
                """,
                (sid, username),
            )

    db.commit()
    cur.close()
    print("SEED_OK disney especiales=", len(inserted_ids), "viewers=", len(viewers))


if __name__ == "__main__":
    main()
