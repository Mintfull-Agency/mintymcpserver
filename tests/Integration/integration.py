"""Integration tests of the riskiest writes on a real PrestaShop shop (standard library only).

  DB_CONTAINER=<MariaDB container> ORDER_LINES_EDITABLE=0|1 python3 -I integration.py <base url> <access key>

Each scenario calls the MCP tools and then reads the database of the shop (docker exec on the
MariaDB container) to check what the write really did: rows created, quantities, amounts, stock,
and that nothing else changed. Scenarios are independent: each creates the order it works on.

The IDs are those of the demo data of the Flashlight image (customer 2 and its address 2, the mugs
6, 7 and 8 without combinations nor tax, carrier 2, order states 2 "Payment accepted" and
5 "Delivered"): another shop needs its own.

ORDER_LINES_EDITABLE (set by run.sh from the PrestaShop version) says whether the order line tools
must work on this core: the scenario does not take it from the module, which could hide them by mistake.
"""
import hashlib, json, os, subprocess, sys, traceback, uuid

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import mcp_client  # noqa: E402

BASE, KEY = sys.argv[1].rstrip('/'), sys.argv[2]
if os.environ.get('ORDER_LINES_EDITABLE') not in ('0', '1') or not os.environ.get('DB_CONTAINER'):
    sys.exit('DB_CONTAINER and ORDER_LINES_EDITABLE=0|1 are required (run.sh sets them).')
DB = os.environ['DB_CONTAINER']
ORDER_LINES_EDITABLE = os.environ['ORDER_LINES_EDITABLE'] == '1'
CUSTOMER, ADDRESS, CARRIER = 2, 2, 2
PAID, DELIVERED = 2, 5


class Failure(Exception):
    pass


def rpc(method, params):
    try:
        return mcp_client.post(BASE, KEY, method, params)
    except ValueError as e:
        raise Failure(f'{method} {json.dumps(params)[:120]}: {e}')


def tool(name, args, expect_error=False):
    """Calls a tool; returns its structured answer, or its error text with expect_error. Fails on an unexpected outcome."""
    data = rpc('tools/call', {'name': name, 'arguments': args})
    if 'error' in data:
        raise Failure(f'{name}: JSON-RPC error {data["error"]}')
    result = data['result']
    text = ' '.join(c.get('text', '') for c in result.get('content', []))
    if bool(result.get('isError')) != expect_error:
        raise Failure(f'{name} {json.dumps(args)}: {"error" if result.get("isError") else "no error"}: {text[:400]}')
    if expect_error:
        if mcp_client.is_internal(result, text):
            raise Failure(f'{name} {json.dumps(args)}: crashed instead of refusing: {text[:400]}')
        return text
    structured = result.get('structuredContent')
    return structured if isinstance(structured, dict) else {}


def tool_names():
    return {t['name'] for t in rpc('tools/list', {})['result']['tools']}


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


def paid_total(order):
    """What the order totals add up to, tax included."""
    return num(float(order['total_products_wt']) + float(order['total_shipping_tax_incl'])
               + float(order['total_wrapping_tax_incl']) - float(order['total_discounts_tax_incl']))


def stock_level(id_product, quantity):
    """Puts the available stock of a product back to a level, so that a kept shop can run the scenarios again."""
    if stock(id_product) != quantity:
        tool('stock_set_quantity', {'product_id': id_product, 'quantity': quantity, 'dry_run': False})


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
    expect(num(order['total_paid_tax_incl']), paid_total(order), 'total paid = products + shipping + wrapping - discounts')
    expect(num(order['total_products_wt']), num(sum(float(d['total_price_tax_incl']) for d in sql(f'SELECT total_price_tax_incl FROM ps_order_detail WHERE id_order = {id_order}'))),
           'products total = sum of the lines')
    expect(count(f'ps_order_history WHERE id_order = {id_order} AND id_order_state = {PAID}'), 1, 'status history')
    expect(count(f'ps_order_payment WHERE order_reference = "{order["reference"]}"'), 1, 'payment recorded')
    expect({p: stock(p) for p in (6, 7)}, {6: before[6] - 2, 7: before[7] - 1}, 'available stock after the order')


ORDER_ARGS = {'id_customer': CUSTOMER, 'products': [{'id_product': 6, 'quantity': 1}, {'id_product': 7, 'quantity': 2}],
              'payment_module': 'ps_wirepayment', 'id_order_state': PAID, 'id_address_delivery': ADDRESS, 'id_carrier': CARRIER}


def footprint():
    """What an order creation leaves in the database: orders, lines, carts, stock of the mugs."""
    row = one('SELECT (SELECT COUNT(*) FROM ps_orders) AS orders, (SELECT COUNT(*) FROM ps_order_detail) AS lines_, '
              '(SELECT COUNT(*) FROM ps_cart) AS carts, (SELECT COALESCE(MAX(id_cart), 0) FROM ps_cart) AS last_cart')
    return {**row, 'stock': (stock(6), stock(7))}


def order_create_dry_run():
    before = footprint()
    preview = tool('order_create', {**ORDER_ARGS, 'dry_run': True})
    expect(preview.get('dry_run'), True, 'dry run answer')
    expect(preview.get('warnings'), None, 'warnings of the dry run (temporary cart not deleted?)')
    # The temporary cart is built then deleted: nothing stays, not even the cart.
    expect(footprint(), before, 'orders, lines, carts and stock after a dry run')
    expect(sorted((l['id_product'], l['quantity']) for l in preview['lines']), [(6, 1), (7, 2)], 'previewed lines')

    # The same call for real: the order is the one previewed.
    id_order = tool('order_create', ORDER_ARGS)['id_order']
    order = one(f'SELECT * FROM ps_orders WHERE id_order = {id_order}')
    expect((num(order['total_products_wt']), num(order['total_shipping_tax_incl']), num(order['total_paid_tax_incl'])),
           (num(preview['total_products_tax_incl']), num(preview['total_shipping_tax_incl']), num(preview['total_paid_tax_incl'])),
           'order created vs dry run totals')


def order_create_idempotency():
    key = str(uuid.uuid4())  # new per run: the scenario also passes on a kept shop
    orders = count('ps_orders')
    first = tool('order_create', {**ORDER_ARGS, 'idempotency_key': key})
    again = tool('order_create', {**ORDER_ARGS, 'idempotency_key': key})
    expect((again['id_order'], again.get('replayed'), first.get('replayed')), (first['id_order'], True, None), 'retry with the same key')
    expect(count('ps_orders'), orders + 1, 'orders created by two calls with one key')
    entry = one(f'SELECT id_order FROM ps_mintymcpserver_order_idempotency WHERE key_hash = "{hashlib.sha256(key.encode()).hexdigest()}"')
    expect(entry['id_order'], str(first['id_order']), 'idempotency entry')

    # A dry run with a used key tells what the real call would do, and writes nothing.
    before = footprint()
    preview = tool('order_create', {**ORDER_ARGS, 'idempotency_key': key, 'dry_run': True})
    expect(preview.get('idempotency_key_used_by'), first['id_order'], 'dry run with a used key')
    other = {**ORDER_ARGS, 'products': [{'id_product': 6, 'quantity': 3}], 'idempotency_key': key}
    preview = tool('order_create', {**other, 'dry_run': True})
    expect('already used with other arguments' in preview.get('idempotency_key', ''), True, 'dry run with a used key and other arguments')

    # The same key with other arguments is refused for that reason, and creates nothing, not even a cart.
    error = tool('order_create', other, expect_error=True)
    expect('already used' in error, True, f'refusal of the same key with other arguments ({error[:200]})')
    expect(footprint(), before, 'orders, lines, carts and stock after the dry runs and the refusal')


def order_writes_dry_run():
    """dry_run on the order writes that default to writing: nothing changes."""
    id_order = new_order([(6, 1)])
    state = lambda: (one(f'SELECT current_state FROM ps_orders WHERE id_order = {id_order}')['current_state'],
                     count(f'ps_order_history WHERE id_order = {id_order}'),
                     count(f'ps_order_payment WHERE order_reference = (SELECT reference FROM ps_orders WHERE id_order = {id_order})'),
                     count(f'ps_order_cart_rule WHERE id_order = {id_order}'))
    before = state()
    tool('order_update', {'id_order': id_order, 'id_order_state': DELIVERED, 'dry_run': True})
    tool('order_add_payment', {'id_order': id_order, 'amount': 1.5, 'payment_method': 'Bank wire', 'dry_run': True})
    tool('order_add_discount', {'id_order': id_order, 'name': 'it', 'type': 'percent', 'value': '10', 'dry_run': True})
    expect(state(), before, 'status, history, payments and discounts after the dry runs')
    tool('order_update', {'id_order': id_order, 'id_order_state': DELIVERED})
    expect(state()[:2], (str(DELIVERED), before[1] + 1), 'status and history after the real change')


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
    slip_line = one(f'SELECT product_quantity, amount_tax_incl FROM ps_order_slip_detail WHERE id_order_slip = {slip["id_order_slip"]}')
    expect((slip_line['product_quantity'], num(slip_line['amount_tax_incl'])), ('1', 5.0), 'credit slip line')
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

    # A new quantity always different from the current one, so that it makes a movement on a kept shop too.
    target = before + 7
    tool('stock_set_quantity', {'product_id': 8, 'quantity': target, 'dry_run': False})
    tool('stock_set_quantity', {'product_id': 8, 'delta': -3, 'dry_run': False})
    expect(stock(8), target - 3, 'available quantity')
    got = tool('stock_get', {'product_id': 8})
    row = one('SELECT physical_quantity, reserved_quantity FROM ps_stock_available WHERE id_product = 8 AND id_product_attribute = 0')
    expect((got['quantity'], got['physical_quantity'], got['reserved_quantity']),
           (target - 3, int(row['physical_quantity']), int(row['reserved_quantity'])), 'stock_get against the database')
    expect(got['physical_quantity'], target - 3 + got['reserved_quantity'], 'physical = available + reserved')
    rows = sql('SELECT physical_quantity, sign, id_employee FROM ps_stock_mvt WHERE id_stock IN '
               '(SELECT id_stock_available FROM ps_stock_available WHERE id_product = 8) ORDER BY id_stock_mvt DESC LIMIT 2')
    expect(len(rows) == 2 and count('ps_stock_mvt WHERE id_stock IN (SELECT id_stock_available FROM ps_stock_available WHERE id_product = 8)') == movements + 2,
           True, 'two stock movements recorded')
    expect((rows[0]['physical_quantity'], rows[0]['sign'], rows[0]['id_employee']), ('3', '-1', '1'), 'movement of the delta')
    expect((rows[1]['physical_quantity'], rows[1]['sign']), ('7', '1'), 'movement of the new quantity')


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
    expect(can_edit, ORDER_LINES_EDITABLE, 'order lines editable on this PrestaShop (order_edit_options)')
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
    expect(num(order['total_paid_tax_incl']), paid_total(order), 'total paid recomputed')


SCENARIOS = [
    order_create, order_create_dry_run, order_create_idempotency, order_writes_dry_run,
    order_refund_partial, order_refund_standard, order_return_products,
    stock_set_quantity, product_update, order_lines,
]

def stock_reset():
    """The orders of the scenarios use up the mugs: back to a known level first."""
    for id_product in (6, 7):
        stock_level(id_product, 300)


failures = []
for scenario in [stock_reset] + SCENARIOS:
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
