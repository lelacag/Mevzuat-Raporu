#!/usr/bin/env python3
"""Build after changing main.css or guest rendering sources.

Install tinycss2==1.4.0, then run python3 tools/build_landing_css.py.
Use --check to verify that the generated stylesheet is current.
"""

import re
import sys
from pathlib import Path

import tinycss2

ROOT = Path(__file__).resolve().parent.parent
SOURCES = [
    'landing.php',
    'includes/landing_header.php',
    'includes/footer.php',
    'includes/accessibility.php',
    'includes/accessibility-menu.php',
    'includes/cookie-notice.php',
    'includes/functions.php',
    'includes/functions_legacy.php',
    'includes/photo_gallery.php',
    'modules/render.php',
    'templates/post-card.php',
    'templates/group-post-card.php',
    'templates/article-block.php',
    'templates/poll-block.php',
    'templates/test-block.php',
    'templates/post-photo-gallery.php',
    'templates/share-menu.php',
]
source_text = '\n'.join((ROOT / path).read_text(encoding='utf-8') for path in SOURCES)
words = set(re.findall(r'[\w-]+', source_text))


def keep_selector(tokens):
    for index, token in enumerate(tokens[:-1]):
        if token.type == 'literal' and token.value == '.' and tokens[index + 1].type == 'ident':
            name = tokens[index + 1].value
            if name not in words and not name.startswith(('accessibility-', 'avatar-size-')):
                return False
    return True


def filter_rules(rules):
    result = []
    for rule in rules:
        if rule.type == 'qualified-rule':
            selectors = []
            current = []
            for token in rule.prelude:
                if token.type == 'literal' and token.value == ',':
                    if keep_selector(current):
                        selectors.append(tinycss2.serialize(current))
                    current = []
                else:
                    current.append(token)
            if keep_selector(current):
                selectors.append(tinycss2.serialize(current))
            if selectors:
                result.append(','.join(selectors) + '{' + tinycss2.serialize(rule.content) + '}')
        elif rule.type == 'at-rule' and rule.content is not None and rule.lower_at_keyword in ('media', 'supports', 'layer', 'container'):
            nested = filter_rules(tinycss2.parse_rule_list(rule.content, skip_comments=True, skip_whitespace=True))
            if nested:
                result.append('@' + rule.at_keyword + tinycss2.serialize(rule.prelude) + '{' + nested + '}')
        else:
            result.append(tinycss2.serialize([rule]))
    return ''.join(result)


css = (ROOT / 'assets/css/main.css').read_text(encoding='utf-8')
output = filter_rules(tinycss2.parse_stylesheet(css, skip_comments=True, skip_whitespace=True)) + '\n'
destination = ROOT / 'assets/css/landing-main.css'
if '--check' in sys.argv:
    if not destination.exists() or destination.read_text(encoding='utf-8') != output:
        sys.exit('Landing CSS is out of date; run tools/build_landing_css.py')
else:
    destination.write_text(output, encoding='utf-8')