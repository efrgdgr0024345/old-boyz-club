"""Offline checks for preserving source page numbers on Poppler retries."""
import runpy
import subprocess
import unittest
from pathlib import Path
from unittest.mock import patch

reader = runpy.run_path('functions/read/packages/pdf/read/__main__.py')
table = "Board of directors meetings held\n" + "JaneBrown 10 9\n" * 5
layout = table.replace("JaneBrown", "Jane Brown")
profile = "Jane Brown\nBCom\nAppointment\nDirector since October 2020\nSkills and experience\nJane Brown has worked in finance."


def poppler(args, **kwargs):
    if args[1] == '-raw':
        Path(args[-1]).write_text("Cover\f" + table + "\f" + profile)
        return subprocess.CompletedProcess(args, 0)
    if args[1:6] != ['-layout', '-f', '2', '-l', '2']:
        raise AssertionError('Wrong retry page')
    return subprocess.CompletedProcess(args, 0, layout.encode())


class ReaderTests(unittest.TestCase):
    def test_layout_keeps_pdf_number_and_profile(self):
        with patch('subprocess.run', side_effect=poppler):
            result = reader['extract'](b'%PDF-test', 'pdftotext')
        self.assertEqual(result['pages'], [
            {'n': 2, 'text': table}, {'n': 2, 'text': layout}, {'n': 3, 'text': profile}])

    def test_timeout_preserves_raw_evidence(self):
        def timeout(args, **kwargs):
            if args[1] == '-layout':
                raise subprocess.TimeoutExpired(args, 10)
            return poppler(args, **kwargs)
        with patch('subprocess.run', side_effect=timeout):
            result = reader['extract'](b'%PDF-test', 'pdftotext')
        self.assertEqual([p['text'] for p in result['pages']], [table, profile])


if __name__ == '__main__':
    unittest.main()
