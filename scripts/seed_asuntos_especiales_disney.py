#!/usr/bin/env python3
"""
Siembra reglas Disney+ de asuntos especiales (idempotente).

El .eml «Tu código de acceso único para Disney+» (verifica el correo MyDisney)
es especial: solo lo consulta el usuario PERINON.

MyDisney usa esa misma plantilla para OTP de acceso, cambio de correo y cambio
de contraseña. Con --activate, esos OTP quedan is_special=1 (nuevos y los ya
guardados que coinciden) y la consulta normal no los muestra.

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

VIEWERS = ("PERINON",)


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

    viewers = list(VIEWERS)
    print("viewers:", viewers)

    if deactivate:
        subjects = tuple(rule[0] for rule in RULES)
        cur.execute(
            """
            SELECT id FROM email_subjects
            WHERE platform_id = %s AND category = 'especial_leer'
              AND subject_line IN (%s, %s, %s, %s, %s)
            """,
            (platform_id, *subjects),
        )
        ids = [
            (r[0] if not isinstance(r, dict) else r["id"])
            for r in cur.fetchall()
        ]
        cur.execute(
            """
            UPDATE email_subjects
            SET active = 0
            WHERE platform_id = %s AND category = 'especial_leer'
              AND subject_line IN (%s, %s, %s, %s, %s)
            """,
            (platform_id, *subjects),
        )
        print("DEACTIVATED disney especial_leer rows=", cur.rowcount)
        restored = 0
        if ids:
            placeholders = ",".join(["%s"] * len(ids))
            cur.execute(
                f"""
                UPDATE codes
                SET is_special = 0, special_subject_id = NULL
                WHERE special_subject_id IN ({placeholders})
                """,
                tuple(ids),
            )
            restored = cur.rowcount
        db.commit()
        print("RESTORED codes to normal=", restored, "subject_ids=", ids)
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

    rule_rows = list(zip(inserted_ids, RULES))
    for sid, _rule in rule_rows:
        cur.execute(
            """
            DELETE FROM email_subject_viewers
            WHERE email_subject_id = %s
              AND UPPER(TRIM(username)) <> 'PERINON'
            """,
            (sid,),
        )
        for username in viewers:
            cur.execute(
                """
                INSERT IGNORE INTO email_subject_viewers (email_subject_id, username)
                VALUES (%s, %s)
                """,
                (sid, username),
            )

    backfilled = 0
    if want_active:
        for sid, (subject, body_match) in rule_rows:
            cur.execute(
                """
                UPDATE codes
                SET is_special = 1, special_subject_id = %s
                WHERE platform_id = %s
                  AND (
                        subject = %s
                        OR subject LIKE %s
                        OR subject LIKE %s
                        OR subject LIKE %s
                        OR subject LIKE %s
                      )
                  AND email_body LIKE %s
                """,
                (
                    sid,
                    platform_id,
                    subject,
                    "Fwd: " + subject + "%",
                    "Re: " + subject + "%",
                    "RV: " + subject + "%",
                    "FW: " + subject + "%",
                    "%" + body_match + "%",
                ),
            )
            backfilled += cur.rowcount
            print("BACKFILL id=", sid, "rows=", cur.rowcount, subject)

    db.commit()
    cur.close()
    print(
        "SEED_OK disney especiales=",
        len(inserted_ids),
        "active=",
        want_active,
        "viewers=",
        viewers,
        "backfill=",
        backfilled,
    )


if __name__ == "__main__":
    main()
