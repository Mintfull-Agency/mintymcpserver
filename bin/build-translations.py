#!/usr/bin/env python3
"""Builds the fr-FR XLIFF catalogues from bin/translations.fr.json (back office) and bin/translations.shop.fr.json (login page)."""
import hashlib, json, pathlib
from xml.sax.saxutils import escape

root = pathlib.Path(__file__).resolve().parent.parent
catalogues = {
    'translations.fr.json': 'ModulesMintymcpserverAdmin.fr-FR.xlf',
    'translations.shop.fr.json': 'ModulesMintymcpserverShop.fr-FR.xlf',
}
for source_file, target_file in catalogues.items():
    pairs = json.loads((root / 'bin' / source_file).read_text(encoding='utf-8'))
    units = []
    for source, target in sorted(pairs.items()):
        uid = hashlib.md5(source.encode('utf-8')).hexdigest()
        units.append(
            f'      <trans-unit id="{uid}" approved="yes">\n'
            f'        <source>{escape(source)}</source>\n'
            f'        <target state="final">{escape(target)}</target>\n'
            f'      </trans-unit>'
        )
    xlf = ('<?xml version="1.0" encoding="UTF-8"?>\n'
           '<xliff xmlns="urn:oasis:names:tc:xliff:document:1.2" version="1.2">\n'
           '  <file original="modules/mintymcpserver" source-language="en" target-language="fr" datatype="plaintext">\n'
           '    <body>\n' + '\n'.join(units) + '\n    </body>\n  </file>\n</xliff>\n')
    out = root / 'translations' / 'fr-FR' / target_file
    out.parent.mkdir(parents=True, exist_ok=True)
    out.write_text(xlf, encoding='utf-8')
    print(f'{len(units)} units written to {out.relative_to(root)}')
