"""Integration tests of the riskiest writes on a real PrestaShop shop (standard library only).

  DB_CONTAINER=<MariaDB container> python3 -I integration.py <base url> <access key>

Each scenario calls the MCP tools and then reads the database of the shop (docker exec on the
MariaDB container) to check what the write really did: rows created, quantities, amounts, stock,
and that nothing else changed. Scenarios are independent: each creates the order it works on.

The IDs are those of the demo data of the Flashlight image (customer 2 and its address 2, the mugs
6, 7 and 8 without combinations nor tax, carrier 2, order states 2 "Payment accepted" and
5 "Delivered"): another shop needs its own.
"""
import json, os, subprocess, sys, traceback, urllib.error, urllib.request

BASE, KEY = sys.argv[1].rstrip('/'), sys.argv[2]
DB = os.environ['DB_CONTAINER']
CUSTOMER, ADDRESS, CARRIER = 2, 2, 2
PAID, DELIVERED = 2, 5


class Failure(Exception):
    pass


def tool(name, args, expect_error=False):
    """Calls a tool; returns its structured answer. Fails on an error unless expect_error."""
    req = urllib.request.Request(
        BASE + '/module/mintymcpserver/mcp',
        data=json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/call',
                         'params': {'name': name, 'arguments': args}}).encode(),
        headers={'Authorization': 'Bearer ' + KEY, 'Content-Type': 'application/json',
                 'Accept': 'application/json, text/event-stream', 'MCP-Protocol-Version': '2025-06-18'})
    try:
        body = urllib.request.urlopen(req, timeout=120).read().decode()
    except urllib.error.HTTPError as e:
        body = e.read().decode()
    try:
        data = json.loads(body)
    except ValueError:
        raise Failure(f'{name}: not JSON: {body[:300]!r}')
    if 'error' in data:
        raise Failure(f'{name}: JSON-RPC error {data["error"]}')
    result = data['result']
    text = ' '.join(c.get('text', '') for c in result.get('content', []))
    if bool(result.get('isError')) != expect_error:
        raise Failure(f'{name} {json.dumps(args)}: {"error" if result.get("isError") else "no error"}: {text[:400]}')
    structured = result.get('structuredContent')
    return structured if isinstance(structured, dict) else {}


def tool_names():
    req = urllib.request.Request(
        BASE + '/module/mintymcpserver/mcp',
        data=json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/list', 'params': {}}).encode(),
        headers={'Authorization': 'Bearer ' + KEY, 'Content-Type': 'application/json',
                 'Accept': 'application/json, text/event-stream', 'MCP-Protocol-Version': '2025-06-18'})
    return {t['name'] for t in json.loads(urllib.request.urlopen(req, timeout=120).read())['result']['tools']}


def sql(query):
    """Rows of a SELECT, as dicts of strings (NULL as None)."""
    out = subprocess.run(['docker', 'exec', DB, 'mariadb', '-uroot', '-pprestashop', 'prestashop', '-B', '-e', query],
                         check=True, capture_output=True, text=True).stdout.splitlines()
    if not out:
        return []
    head = out[0].split('\t')
    return [dict(zip(head, (None if v == 'NULL' else v for v in line.split('\t')))) for line in out[1:]]


def one(query):
    rows = sql(query)
    if len(rows) != 1:
        raise Failure(f'{len(rows)} rows for: {query}')
    return rows[0]


def num(value):
    return round(float(value), 2)


def expect(actual, expected, what):
    if actual != expected:
        raise Failure(f'{what}: {actual!r}, expected {expected!r}')


def stock(id_product):
    return int(one(f'SELECT quantity FROM ps_stock_available WHERE id_product = {id_product} AND id_product_attribute = 0')['quantity'])


def count(query):
    return int(one(f'SELECT COUNT(*) AS n FROM {query}')['n'])


def new_order(lines, state=PAID):
    order = tool('order_create', {'id_customer': CUSTOMER, 'products': [{'id_product': p, 'quantity': q} for p, q in lines],
                                  'payment_module': 'ps_wirepayment', 'id_order_state': state,
                                  'id_address_delivery': ADDRESS, 'id_carrier': CARRIER})
    return order['id_order']


def detail(id_order, id_product):
    return one(f'SELECT * FROM ps_order_detail WHERE id_order = {id_order} AND product_id = {id_product}')


# --- Scenarios -----------------------------------------------------------------------------------

def order_create():
    before = {p: stock(p) for p in (6, 7)}
    answer = tool('order_create', {'id_customer': CUSTOMER, 'products': [{'id_product': 6, 'quantity': 2}, {'id_product': 7, 'quantity': 1}],
                                   'payment_module': 'ps_wirepayment', 'id_order_state': PAID,
                                   'id_address_delivery': ADDRESS, 'id_carrier': CARRIER})
    id_order = answer['id_order']
    order = one(f'SELECT * FROM ps_orders WHERE id_order = {id_order}')
    expect((order['id_customer'], order['current_state'], order['valid'], order['module']),
           (str(CUSTOMER), str(PAID), '1', 'ps_wirepayment'), 'customer, status, valid, payment module')
    lines = {d['product_id']: int(d['product_quantity']) for d in sql(f'SELECT product_id, product_quantity FROM ps_order_detail WHERE id_order = {id_order}')}
    expect(lines, {'6': 2, '7': 1}, 'order lines')
    expect(num(order['total_paid_tax_incl']), num(answer['total_paid_tax_incl']), 'total paid stored vs answered')
    expect(num(order['total_paid_tax_incl']),
           num(float(order['total_products_wt']) + float(order['total_shipping_tax_incl']) - float(order['total_discounts_tax_incl'])),
           'total paid = products + shipping - discounts')
    expect(num(order['total_products_wt']), num(sum(float(d['total_price_tax_incl']) for d in sql(f'SELECT total_price_tax_incl FROM ps_order_detail WHERE id_order = {id_order}'))),
           'products total = sum of the lines')
    expect(count(f'ps_order_history WHERE id_order = {id_order} AND id_order_state = {PAID}'), 1, 'status history')
    expect(count(f'ps_order_payment WHERE order_reference = "{order["reference"]}"'), 1, 'payment recorded')
    expect({p: stock(p) for p in (6, 7)}, {6: before[6] - 2, 7: before[7] - 1}, 'available stock after the order')


def order_refund_partial():
    id_order = new_order([(6, 2)])
    line = detail(id_order, 6)
    before = stock(6)
    args = {'id_order': id_order, 'lines': [{'id_order_detail': int(line['id_order_detail']), 'quantity': 1, 'amount': 5}], 'shipping_amount': 2}
    tool('order_refund_partial', args)  # dry_run by default
    expect(count(f'ps_order_slip WHERE id_order = {id_order}'), 0, 'credit slips after a dry run')
    expect(stock(6), before, 'stock after a dry run')

    tool('order_refund_partial', {**args, 'dry_run': False})
    slip = one(f'SELECT * FROM ps_order_slip WHERE id_order = {id_order}')
    expect((num(slip['total_products_tax_incl']), num(slip['total_shipping_tax_incl'])), (5.0, 2.0), 'credit slip products and shipping')
    expect(one(f'SELECT product_quantity, amount_tax_incl FROM ps_order_slip_detail WHERE id_order_slip = {slip["id_order_slip"]}'),
           {'product_quantity': '1', 'amount_tax_incl': '5.000000'}, 'credit slip line')
    line = detail(id_order, 6)
    expect((line['product_quantity_refunded'], num(line['total_refunded_tax_incl'])), ('1', 5.0), 'refunded quantity and amount of the line')
    # Not delivered: the refunded quantity goes back in stock.
    expect(stock(6), before + 1, 'stock after the refund of an order not delivered')


def order_refund_standard():
    id_order = new_order([(6, 1), (7, 2)])
    line = detail(id_order, 7)
    before = {p: stock(p) for p in (6, 7)}
    tool('order_refund_standard', {'id_order': id_order, 'lines': [{'id_order_detail': int(line['id_order_detail']), 'quantity': 2}],
                                   'refund_shipping': True, 'dry_run': False})
    order = one(f'SELECT total_shipping_tax_incl FROM ps_orders WHERE id_order = {id_order}')
    slip = one(f'SELECT * FROM ps_order_slip WHERE id_order = {id_order}')
    expect((num(slip['total_products_tax_incl']), num(slip['total_shipping_tax_incl'])),
           (num(2 * float(line['unit_price_tax_incl'])), num(order['total_shipping_tax_incl'])), 'credit slip products and shipping')
    expect(detail(id_order, 7)['product_quantity_refunded'], '2', 'refunded quantity')
    expect(detail(id_order, 6)['product_quantity_refunded'], '0', 'line not refunded')
    expect({p: stock(p) for p in (6, 7)}, {6: before[6], 7: before[7] + 2}, 'stock after a standard refund')


def order_return_products():
    id_order = new_order([(6, 1), (7, 1)])
    tool('order_update', {'id_order': id_order, 'id_order_state': DELIVERED})
    expect(one(f'SELECT current_state FROM ps_orders WHERE id_order = {id_order}')['current_state'], str(DELIVERED), 'order delivered')
    before = {p: stock(p) for p in (6, 7)}
    restocked, kept = detail(id_order, 6), detail(id_order, 7)
    tool('order_return_products', {'id_order': id_order, 'lines': [{'id_order_detail': int(restocked['id_order_detail']), 'quantity': 1}],
                                   'restock': True, 'dry_run': False})
    tool('order_return_products', {'id_order': id_order, 'lines': [{'id_order_detail': int(kept['id_order_detail']), 'quantity': 1}],
                                   'restock': False, 'dry_run': False})
    expect(count(f'ps_order_slip WHERE id_order = {id_order}'), 2, 'one credit slip per return')
    expect((detail(id_order, 6)['product_quantity_return'], detail(id_order, 6)['product_quantity_reinjected']), ('1', '1'), 'returned and restocked line')
    expect((detail(id_order, 7)['product_quantity_return'], detail(id_order, 7)['product_quantity_reinjected']), ('1', '0'), 'returned line not restocked')
    expect({p: stock(p) for p in (6, 7)}, {6: before[6] + 1, 7: before[7]}, 'stock after the returns')


def stock_set_quantity():
    movements = count('ps_stock_mvt WHERE id_stock IN (SELECT id_stock_available FROM ps_stock_available WHERE id_product = 8)')
    before = stock(8)
    tool('stock_set_quantity', {'product_id': 8, 'quantity': before + 40})  # dry_run by default
    expect(stock(8), before, 'stock after a dry run')

    tool('stock_set_quantity', {'product_id': 8, 'quantity': 50, 'dry_run': False})
    tool('stock_set_quantity', {'product_id': 8, 'delta': -3, 'dry_run': False})
    expect(stock(8), 47, 'available quantity')
    got = tool('stock_get', {'product_id': 8})
    row = one('SELECT physical_quantity, reserved_quantity FROM ps_stock_available WHERE id_product = 8 AND id_product_attribute = 0')
    expect((got['quantity'], got['physical_quantity'], got['reserved_quantity']),
           (47, int(row['physical_quantity']), int(row['reserved_quantity'])), 'stock_get against the database')
    expect(got['physical_quantity'], 47 + got['reserved_quantity'], 'physical = available + reserved')
    rows = sql('SELECT physical_quantity, sign, id_employee FROM ps_stock_mvt WHERE id_stock IN '
               '(SELECT id_stock_available FROM ps_stock_available WHERE id_product = 8) ORDER BY id_stock_mvt DESC LIMIT 2')
    expect(len(rows) == 2 and count('ps_stock_mvt WHERE id_stock IN (SELECT id_stock_available FROM ps_stock_available WHERE id_product = 8)') == movements + 2,
           True, 'two stock movements recorded')
    expect((rows[0]['physical_quantity'], rows[0]['sign'], rows[0]['id_employee']), ('3', '-1', '1'), 'movement of the delta')
    expect((rows[1]['physical_quantity'], rows[1]['sign']), (str(abs(50 - before)), '1' if 50 >= before else '-1'), 'movement of the new quantity')


PRODUCT_IGNORED = {'date_upd'}


def product_update():
    product = lambda: one('SELECT * FROM ps_product WHERE id_product = 8')
    shop = lambda: one('SELECT * FROM ps_product_shop WHERE id_product = 8 AND id_shop = 1')
    texts = lambda: sql('SELECT * FROM ps_product_lang WHERE id_product = 8 ORDER BY id_lang, id_shop')
    before = (product(), shop(), texts(), stock(8))
    # New values derived from the current ones, so that the scenario also passes on a shop kept from a previous run.
    reference, price = f'it-{int(before[0]["id_product"])}-{int(float(before[1]["price"]) * 100)}', num(float(before[1]['price']) + 1.25)
    tool('product_update', {'id_product': 8, 'reference': reference, 'price_tax_excl': price})
    after = (product(), shop(), texts(), stock(8))

    def changed(old, new):
        return {k for k in old if old[k] != new[k]} - PRODUCT_IGNORED

    expect(changed(before[0], after[0]), {'reference', 'price'}, 'ps_product columns changed')
    expect(changed(before[1], after[1]), {'price'}, 'ps_product_shop columns changed')
    expect((after[0]['reference'], num(after[0]['price']), num(after[1]['price'])), (reference, price, price), 'new values')
    expect(after[2], before[2], 'ps_product_lang unchanged')
    expect(after[3], before[3], 'stock unchanged')


def order_lines():
    """Order line tools: listed where the core can edit lines outside the back office (9.0, 9.1)."""
    names = tool_names()
    line_tools = {'order_add_product', 'order_update_product', 'order_delete_product'}
    # An order not shipped: its lines are editable wherever the core lets the module do it.
    can_edit = tool('order_edit_options', {'id_order': new_order([(6, 1)])})['available_actions']['order_add_product']
    if not can_edit:
        expect(line_tools & names, set(), 'order line tools not listed on this PrestaShop')
        print('  (order lines not editable outside the back office on this PrestaShop: tools not listed, checked)')
        return
    expect(line_tools <= names, True, 'order line tools listed')
    id_order = new_order([(6, 1)])
    tool('order_add_product', {'id_order': id_order, 'id_product': 7, 'quantity': 2, 'unit_price_tax_incl': 11.9})
    line = detail(id_order, 7)
    expect(line['product_quantity'], '2', 'added line')
    tool('order_update_product', {'id_order': id_order, 'id_order_detail': int(line['id_order_detail']), 'quantity': 3, 'unit_price_tax_incl': 10})
    expect((detail(id_order, 7)['product_quantity'], num(detail(id_order, 7)['total_price_tax_incl'])), ('3', 30.0), 'updated line')
    removed = {'id_order': id_order, 'id_order_detail': int(detail(id_order, 6)['id_order_detail'])}
    tool('order_delete_product', removed)  # dry_run by default
    expect(count(f'ps_order_detail WHERE id_order = {id_order}'), 2, 'lines after a dry run')
    tool('order_delete_product', {**removed, 'dry_run': False})
    expect(count(f'ps_order_detail WHERE id_order = {id_order}'), 1, 'lines after the deletion')
    order = one(f'SELECT * FROM ps_orders WHERE id_order = {id_order}')
    expect(num(order['total_products_wt']), 30.0, 'products total recomputed')
    expect(num(order['total_paid_tax_incl']),
           num(float(order['total_products_wt']) + float(order['total_shipping_tax_incl']) - float(order['total_discounts_tax_incl'])),
           'total paid recomputed')


SCENARIOS = [order_create, order_refund_partial, order_refund_standard, order_return_products,
             stock_set_quantity, product_update, order_lines]

failures = []
for scenario in SCENARIOS:
    try:
        scenario()
        print(f'ok    {scenario.__name__}')
    except Failure as e:
        failures.append(scenario.__name__)
        print(f'FAIL  {scenario.__name__}: {e}')
    except Exception:
        failures.append(scenario.__name__)
        print(f'FAIL  {scenario.__name__}:\n{traceback.format_exc()}')

if failures:
    print(f'{len(failures)} scenario(s) failed: {", ".join(failures)}')
    sys.exit(1)
print(f'{len(SCENARIOS)} scenarios passed')
