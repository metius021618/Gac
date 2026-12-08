#!/usr/bin/env python3
"""
Siembra reglas Disney+ de asuntos especiales (idempotente).

IMPORTANTE: MyDisney usa la MISMA plantilla (asunto + cuerpo «verifica el correo»)
para OTP de acceso, cambio de correo y cambio de contraseña. Activar estas reglas
como especial_leer hace que TODOS esos OTP queden solo para viewers / clave maestra.

Por defecto se insertan en active=0 (listas en Admin). Pasar --activate para activarlas.

Uso:
  python3 scripts/seed_asuntos_especiales_disney.py
  python3 scripts/seed_asuntos_especiales_disney.py --activate
  python3 scripts/seed_asuntos_especiales_disney.py --deactivate
"""
import os
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, ROOT)
os.chdir(ROOT)

from cron.database import Database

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

COPY_VIEWERS_FROM_SUBJECT = "Tu código de verificación"
EXTRA_VIEWERS = ("PERINON",)


def main():
    activate = "--activate" in sys.argv
    deactivate = "--deactivate" in sys.argv
    want_active = 1 if activate else 0

    db = Database.get_connection()
    cur = db.cursor()
    cur.execute("SELECT id FROM platforms WHERE LOWER(name)='disney' LIMIT 1")
    row = cur.fetchone()
    if not row:
        print("FAIL: plataforma disney no encontrada")
        sys.exit(1)
    platform_id = row[0] if not isinstance(row, dict) else row["id"]

    cur.execute(
        """
        SELECT DISTINCT v.username
        FROM email_subject_viewers v
        INNER JOIN email_subjects es ON es.id = v.email_subject_id
        WHERE es.subject_line = %s AND es.category = 'especial_leer'
        """,
        (COPY_VIEWERS_FROM_SUBJECT,),
    )
    viewers = {
        (r[0] if not isinstance(r, dict) else r["username"]).strip()
        for r in cur.fetchall()
    }
    viewers.update(EXTRA_VIEWERS)
    viewers = sorted(u for u in viewers if u)
    print("viewers:", viewers)

    if deactivate:
        cur.execute(
            """
            UPDATE email_subjects
            SET active = 0
            WHERE platform_id = %s AND category = 'especial_leer'
              AND subject_line IN (%s, %s, %s, %s, %s)
            """,
            (
                platform_id,
                RULES[0][0],
                RULES[1][0],
                RULES[2][0],
                RULES[3][0],
                RULES[4][0],
            ),
        )
        db.commit()
        print("DEACTIVATED disney especial_leer rows=", cur.rowcount)
        cur.close()
        return

    inserted_ids = []
    for subject, body_match in RULES:
        cur.execute(
            """
            SELECT id, active FROM email_subjects
            WHERE platform_id=%s AND category='especial_leer'
              AND subject_line=%s AND body_match=%s
            LIMIT 1
            """,
            (platform_id, subject, body_match),
        )
        existing = cur.fetchone()
        if existing:
            sid = existing[0] if not isinstance(existing, dict) else existing["id"]
            cur.execute(
                "UPDATE email_subjects SET active=%s, special_action='leer' WHERE id=%s",
                (want_active, sid),
            )
            print("UPDATE id=", sid, "active=", want_active, subject)
            inserted_ids.append(sid)
            continue
        cur.execute(
            """
            INSERT INTO email_subjects
              (platform_id, subject_line, category, body_match, special_action, active)
            VALUES (%s, %s, 'especial_leer', %s, 'leer', %s)
            """,
            (platform_id, subject, body_match, want_active),
        )
        sid = cur.lastrowid
        print("INSERT id=", sid, "active=", want_active, subject)
        inserted_ids.append(sid)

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
    print(
        "SEED_OK disney especiales=",
        len(inserted_ids),
        "active=",
        want_active,
        "viewers=",
        len(viewers),
    )
    if want_active:
        print(
            "WARN: plantilla MyDisney única → OTP de login también queda especial "
            "(solo viewers / clave maestra)."
        )


if __name__ == "__main__":
    main()
