"""Verify MailService delivery against a disposable loopback SMTP catcher."""

import subprocess
import unittest
from email import policy
from email.parser import BytesParser
from pathlib import Path
from queue import Queue

from aiosmtpd.controller import Controller


FIXTURES = Path(__file__).resolve().parents[1] / "Fixtures"


class Catcher:
    def __init__(self):
        self.messages = Queue()

    async def handle_DATA(self, server, session, envelope):
        if "rejected@example.test" in envelope.rcpt_tos:
            return "550 Test recipient rejected"
        self.messages.put((envelope.rcpt_tos, envelope.original_content))
        return "250 Message captured"


class MailDeliveryTest(unittest.TestCase):
    def setUp(self):
        self.catcher = Catcher()
        controller = Controller(self.catcher, hostname="127.0.0.1", port=11025)
        controller.start()
        self.addCleanup(controller.stop)

    def send(self, transport, recipient):
        return subprocess.run(
            ["php", "-d", f"sendmail_path={FIXTURES / 'sendmail'}",
             FIXTURES / "mail-delivery.php", transport, recipient],
            capture_output=True, text=True, timeout=15,
        )

    def test_delivery(self):
        for transport in ("smtp", "sendmail"):
            with self.subTest(transport=transport):
                result = self.send(transport, "to@example.test")
                self.assertEqual(result.returncode, 0, result.stderr)
                recipients, raw = self.catcher.messages.get(timeout=2)
                self.assertCountEqual(recipients, [
                    "to@example.test", "cc@example.test", "cc2@example.test",
                    "blind@example.test", "blind2@example.test",
                ])
                message = BytesParser(policy=policy.default).parsebytes(raw)
                self.assertEqual(str(message["To"]), "to@example.test")
                self.assertEqual(str(message["Cc"]), "cc@example.test, cc2@example.test")
                self.assertEqual(str(message["Reply-To"]), "reply@example.test")
                self.assertNotIn("Bcc", message)
                self.assertNotIn(b"blind@example.test", raw)
                self.assertNotIn(b"blind2@example.test", raw)

    def test_delivery_failure(self):
        for transport in ("smtp", "sendmail"):
            with self.subTest(transport=transport):
                result = self.send(transport, "rejected@example.test")
                self.assertEqual(result.returncode, 3, result.stderr)
                self.assertTrue(self.catcher.messages.empty())


if __name__ == "__main__":
    unittest.main()
