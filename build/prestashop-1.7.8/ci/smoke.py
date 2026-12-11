"""CI smoke test of the MCP endpoint of a shop (standard library only).

  python3 -I smoke.py <base url> <access key> <expected tool count>

Fails when the tool list does not have the expected size, when a call does not answer JSON-RPC,
or when a tool reports an internal error (an exception inside PrestaShop or the module): error code
"internal_error" in structuredContent, or a "(reference ...)" in the text, so that rewording one of
them is not enough to hide a failure. Refusals of the generated arguments ("does not exist",
"nothing to update"...) are expected and pass.
"""
import json, re, sys, urllib.request, urllib.error

BASE, KEY, EXPECTED = sys.argv[1].rstrip('/'), sys.argv[2], int(sys.argv[3])
failures = []


def call(method, params, fail=True):
    req = urllib.request.Request(
        BASE + '/module/mintymcpserver/mcp',
        data=json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': method, 'params': params}).encode(),
        headers={'Authorization': 'Bearer ' + KEY, 'Content-Type': 'application/json',
                 'Accept': 'application/json, text/event-stream', 'MCP-Protocol-Version': '2025-06-18'})
    try:
        body = urllib.request.urlopen(req, timeout=120).read().decode()
    except urllib.error.HTTPError as e:
        body = e.read().decode()
    try:
        data = json.loads(body)
    except ValueError:
        failures.append(f'{method} {json.dumps(params)[:120]}: not JSON: {body[:300]!r}')
        return None
    if 'error' in data:
        failures.append(f'{method} {json.dumps(params)[:120]}: {data["error"]}')
        return None
    result = data['result']
    text = ' '.join(c.get('text', '') for c in result.get('content', []))
    if result.get('isError') and is_internal(result, text) and fail:
        failures.append(f'{params.get("name")}: {text[:300]}')
    return result, text


def is_internal(result, text):
    error = (result.get('structuredContent') or {}).get('error') or {}
    return error.get('code') == 'internal_error' or re.search(r'\(reference [0-9a-f]+\)', text) is not None


def sample(name, schema):
    kind = schema.get('type')
    if isinstance(kind, list):
        kind = [k for k in kind if k != 'null'][0]
    if 'enum' in schema:
        return schema['enum'][0]
    if 'default' in schema:
        return schema['default']
    if kind == 'integer':
        return max(1, schema.get('minimum', 1))
    if kind == 'number':
        return 1
    if kind == 'boolean':
        return name == 'dry_run'
    if kind == 'array':
        return [sample(name, schema.get('items', {}))] if schema.get('minItems', 0) else []
    if kind == 'object':
        return {k: sample(k, v) for k, v in schema.get('properties', {}).items() if k in schema.get('required', [])}
    return 'http://localhost/' if 'url' in name else 'test'


listed = call('tools/list', {})
tools = listed[0]['tools'] if listed else []
print(f'{len(tools)} tools')
if len(tools) != EXPECTED:
    failures.append(f'tools/list: {len(tools)} tools, {EXPECTED} expected')

# Every read-only tool, with generated arguments.
for tool in tools:
    if not tool.get('annotations', {}).get('readOnlyHint'):
        continue
    schema = tool['inputSchema']
    args = {k: sample(k, v) for k, v in schema.get('properties', {}).items() if k in schema.get('required', [])}
    call('tools/call', {'name': tool['name'], 'arguments': args})


# The listed tools by name: their input schema says which writes need a confirmation_token.
listed_tools = {tool['name']: tool for tool in tools}


def answer_of(name, args):
    """The structured answer of a call that must succeed, None (and a failure) otherwise."""
    answer = call('tools/call', {'name': name, 'arguments': args}, fail=False)
    if answer and answer[0].get('isError'):
        failures.append(f'{name}: {answer[1][:300]}')
    if not answer or answer[0].get('isError'):
        return None
    structured = answer[0].get('structuredContent')
    if isinstance(structured, dict):
        return structured
    try:
        return json.loads(answer[0]['content'][0]['text'])
    except (KeyError, IndexError, ValueError):
        return {}


def run(name, args):
    """Runs a tool. A write that takes a confirmation_token goes through its simulation first,
    whose token confirms the write ("Confirm risky writes with their simulation" is on after a
    fresh install), as an AI client does; a call that asks for the simulation only stays one call."""
    schema = listed_tools.get(name, {}).get('inputSchema', {})
    if 'confirmation_token' in schema.get('properties', {}) and args.get('dry_run') is not True:
        preview = answer_of(name, {**args, 'dry_run': True})
        if preview is None:
            return {}
        token = preview.get('confirmation_token')
        if not isinstance(token, str) or not token:
            failures.append(f'{name}: the dry run returned no confirmation_token: {json.dumps(preview)[:300]}')
            return {}
        args = {**args, 'dry_run': False, 'confirmation_token': token}
    return answer_of(name, args) or {}


# Writes that go through the core order commands and the PrestaShop-version differences.
# The IDs are those of the demo data of the Flashlight image (customer 2 and its address 2,
# products 6 and 8, carrier 2, order state 10 "Awaiting bank wire payment", feature 1, attribute
# group 1): another shop needs its own.
order = run('order_create', {'id_customer': 2, 'products': [{'id_product': 6, 'quantity': 2}],
                             'payment_module': 'ps_wirepayment', 'id_order_state': 10,
                             'id_address_delivery': 2, 'id_address_invoice': 2, 'id_carrier': 2})
id_order = order.get('id_order')
if id_order:
    detail = (run('order_get', {'id_order': id_order}).get('lines') or [{}])[0].get('id_order_detail')
    run('order_add_product', {'id_order': id_order, 'id_product': 8, 'quantity': 1, 'unit_price_tax_incl': 11.9})
    run('order_add_payment', {'id_order': id_order, 'amount': 1.5, 'payment_method': 'Bank wire'})
    run('order_add_discount', {'id_order': id_order, 'name': 'ci', 'type': 'percent', 'value': '10'})
    run('order_update', {'id_order': id_order, 'tracking_number': 'CI1', 'internal_note': 'ci'})
    if detail:
        run('order_cancel_products', {'id_order': id_order, 'lines': [{'id_order_detail': detail, 'quantity': 1}], 'dry_run': False})
        run('order_refund_partial', {'id_order': id_order, 'lines': [{'id_order_detail': detail, 'quantity': 1, 'amount': 1}], 'dry_run': True})

# GD: an image is a resource on PHP 7, an object on PHP 8; a failed decode only drops the preview.
previews = call('tools/call', {'name': 'catalog_get_product_images', 'arguments': {'product_ids': [6], 'previews': True}})
if not previews or not any(c.get('type') == 'image' for c in previews[0].get('content', [])):
    failures.append('catalog_get_product_images: no preview of the photos of product 6')
run('feature_value_create', {'feature_id': 1, 'value': 'ci'})
run('attribute_value_create', {'attribute_group_id': 1, 'name': 'ci'})

if failures:
    print(f'{len(failures)} failure(s):')
    print('\n'.join('- ' + f for f in failures))
    sys.exit(1)
print('MCP smoke test passed')
