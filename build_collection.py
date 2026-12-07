import json, os
base='/mnt/data/afrik-wallet-core-postman'

# Common Postman scripts. Mutating operations are intentionally opt-in and test-key gated.
SAFE_WRITE = r'''const enabled = pm.environment.get("allow_test_writes") === "true";
const key = pm.environment.get("api_key") || "";
const network = pm.environment.get("bitcoin_network") || "";
if (!enabled) throw new Error("Blocked: set allow_test_writes=true only after confirming this is an isolated sandbox.");
if (network !== "testnet4") throw new Error("Blocked: bitcoin_network must be testnet4 for this collection.");
if (!key.startsWith("afrik_test_sk_")) throw new Error("Blocked: use a sandbox afrik_test_sk_ API key, never a live key.");'''
MOBILE_WRITE = SAFE_WRITE + r'''
if (pm.environment.get("allow_mobile_money_sandbox") !== "true") throw new Error("Blocked: explicitly confirm CamPay sandbox credentials by setting allow_mobile_money_sandbox=true.");'''
LIGHTNING_WRITE = SAFE_WRITE + r'''
if ((pm.environment.get("lightning_network") || "") !== "testnet4") throw new Error("Blocked: confirm LND is connected to testnet4 before enabling Lightning writes.");'''

TESTS = r'''pm.test("HTTP response is successful", function () {
    pm.expect(pm.response.code).to.be.oneOf([200, 201, 202]);
});
pm.test("Response is JSON", function () {
    pm.expect(pm.response.headers.get("Content-Type") || "").to.include("application/json");
});
let body = {};
pm.test("Response has success=true", function () {
    body = pm.response.json();
    pm.expect(body.success).to.eql(true);
});
if (body && body.data) {
    if (body.data.id !== undefined) pm.environment.set("last_resource_id", String(body.data.id));
    if (body.data.reference) pm.environment.set("last_reference", String(body.data.reference));
    if (body.data.request_reference) pm.environment.set("last_request_reference", String(body.data.request_reference));
    if (body.data.address) pm.environment.set("last_receiving_address", String(body.data.address));
}'''

def req(name, method, path, scope=None, body=None, query=None, pre=None, note=None, tests=TESTS, auth=True):
    h=[]
    if method in ('POST','PUT','PATCH'):
        h.append({'key':'Accept','value':'application/json'})
        h.append({'key':'Content-Type','value':'application/json'})
    else:
        h.append({'key':'Accept','value':'application/json'})
    if method=='POST' and body is not None and ('Idempotency-Key' in (note or '') or path in ['/payment-requests','/payouts','/lightning/invoices','/lightning/payments','/mobile-money/quotes']):
        h.append({'key':'Idempotency-Key','value':'{{idempotency_key}}','type':'text'})
    raw_url='{{base_url}}'+path
    if query:
        raw_url += '?' + '&'.join(k+'='+v for k,v in query)
    item={'name':name,'request':{'method':method,'header':h,'url':raw_url}}
    if body is not None:
        item['request']['body']={'mode':'raw','raw':json.dumps(body,indent=2),'options':{'raw':{'language':'json'}}}
    if note: item['request']['description']=note
    if auth:
        item['request']['auth']={'type':'bearer','bearer':[{'key':'token','value':'{{api_key}}','type':'string'}]}
    else:
        item['request']['auth']={'type':'noauth'}
    ev=[]
    if pre: ev.append({'listen':'prerequest','script':{'type':'text/javascript','exec':pre.splitlines()}})
    if tests: ev.append({'listen':'test','script':{'type':'text/javascript','exec':tests.splitlines()}})
    if ev: item['event']=ev
    return item

def folder(name, items, description=''):
    return {'name':name,'description':description,'item':items}

items=[]
items.append(folder('00 - Authentication and account',[
    req('Get developer account context','GET','/api/v1/me',tests=TESTS),
    req('Reject missing API key (expected 401)','GET','/api/v1/me',tests=r'''pm.test("Missing credentials are rejected", function () { pm.response.to.have.status(401); });''',auth=False),
], 'Start here. The first request validates the sandbox API key. The second is a negative authentication check.'))
items.append(folder('01 - Wallet and read-only data',[
    req('Get wallet','GET','/api/v1/wallet'),
    req('Get wallet balance','GET','/api/v1/wallet/balance'),
    req('List transactions','GET','/api/v1/transactions',query=[('per_page','20')]),
    req('List deposits','GET','/api/v1/deposits',query=[('per_page','20')]),
    req('List confirmed deposits','GET','/api/v1/deposits',query=[('status','confirmed'),('per_page','20')]),
    req('Get deposit by numeric ID','GET','/api/v1/deposits/{{deposit_id}}'),
    req('List API request logs','GET','/api/v1/requests',query=[('per_page','25')]),
    req('Get API usage','GET','/api/v1/usage'),
], 'Read-only requests. Deposit detail requires deposit_id from a deposit list response.'))
items.append(folder('02 - Wallet receiving and payment requests',[
    req('Create or retrieve BTC receiving address','POST','/api/v1/wallet/address',body={},pre=SAFE_WRITE,note='Creates or returns the sandbox wallet receiving address. Requires Bitcoin Core testnet4 to be correctly configured.'),
    req('Create payment request','POST','/api/v1/payment-requests',body={'amount_sats':10000,'reference':'{{payment_reference}}','description':'Postman sandbox payment request','expires_in_minutes':30},pre=SAFE_WRITE,note='Creates an on-chain payment request and may allocate a receiving address. Use only on testnet4. Reuse the same Idempotency-Key when retrying an uncertain request.'),
    req('List payment requests','GET','/api/v1/payment-requests',query=[('per_page','20')]),
    req('Get payment request by UUID','GET','/api/v1/payment-requests/{{payment_request_uuid}}'),
], 'State-changing requests are guarded. Fill payment_request_uuid from the create response.'))
items.append(folder('03 - Bitcoin payouts (sandbox only)',[
    req('Create Bitcoin payout (prepares reservation)','POST','/api/v1/payouts',body={'recipient_address':'{{testnet_recipient_address}}','amount_sats':1000},pre=SAFE_WRITE,note='Creates a payout request. Supply a valid testnet4 address belonging to a test wallet. This is not a broadcast endpoint.'),
    req('List Bitcoin payouts','GET','/api/v1/payouts',query=[('per_page','20')]),
    req('Get Bitcoin payout by ID','GET','/api/v1/payouts/{{payout_id}}'),
    req('Authorize Bitcoin payout (HIGH RISK)','POST','/api/v1/payouts/{{payout_id}}/authorize',body={'code':'{{totp_code}}'},pre=SAFE_WRITE,note='High-risk operation. Requires a valid six-digit TOTP. Only use a sandbox/testnet payout and confirm the Bitcoin Core node is testnet4. Authorization may queue processing.'),
], 'Do not authorize any payout until the testnet node and payout worker are confirmed isolated from mainnet.'))
items.append(folder('04 - Lightning (sandbox only)',[
    req('Get Lightning status','GET','/api/v1/lightning/status'),
    req('Get Lightning balance','GET','/api/v1/lightning/balance'),
    req('Create Lightning invoice','POST','/api/v1/lightning/invoices',body={'amount_sats':1000,'memo':'Postman sandbox invoice'},pre=LIGHTNING_WRITE,note='Creates an invoice on the configured LND network. Confirm LND testnet4 before enabling writes.'),
    req('List Lightning payments','GET','/api/v1/lightning/payments',query=[('direction','incoming'),('per_page','20')]),
    req('Get Lightning request status','GET','/api/v1/lightning/requests/{{lightning_request_reference}}'),
    req('Get Lightning payment by ID','GET','/api/v1/lightning/payments/{{lightning_payment_id}}'),
    req('Prepare outgoing Lightning payment','POST','/api/v1/lightning/payments',body={'payment_request':'{{lightning_invoice}}'},pre=LIGHTNING_WRITE,note='Prepares and decodes a Lightning payment. It does not authorize payment. Use only a testnet4 invoice.'),
    req('Authorize outgoing Lightning payment (HIGH RISK)','POST','/api/v1/lightning/payments/{{lightning_payment_id}}/authorize',body={'code':'{{totp_code}}'},pre=LIGHTNING_WRITE,note='High-risk operation. Sends the prepared payment after Google Authenticator authorization. Use only a testnet4 invoice and isolated LND test environment.'),
    req('Cancel unpaid Lightning invoice','POST','/api/v1/lightning/invoices/{{lightning_payment_id}}/cancel',body={},pre=LIGHTNING_WRITE,note='Cancels an unpaid invoice if supported by its current state. Confirm LND testnet4.'),
], 'Lightning has its own network binding. Confirm LND network separately from Bitcoin Core. Never use a mainnet invoice in this folder.'))
items.append(folder('05 - Cameroon Mobile Money (provider sandbox only)',[
    req('Create BTC-funded XAF quote (MTN)','POST','/api/v1/mobile-money/quotes',body={'operator':'MTN','phone':'{{cameroon_test_phone}}','amount_mode':'XAF','amount_xaf':'1000','wallet_source':'onchain'},pre=MOBILE_WRITE,note='Creates a quote only. API supports Cameroon MTN or ORANGE. Use a provider-approved sandbox test number. funding_source is prohibited and internal wallet funding is used.'),
    req('Create BTC-funded XAF quote (ORANGE)','POST','/api/v1/mobile-money/quotes',body={'operator':'ORANGE','phone':'{{cameroon_test_phone}}','amount_mode':'XAF','amount_xaf':'1000','wallet_source':'onchain'},pre=MOBILE_WRITE,note='Creates a quote only. Use a provider-approved sandbox test number.'),
    req('Create Lightning-funded XAF quote','POST','/api/v1/mobile-money/quotes',body={'operator':'MTN','phone':'{{cameroon_test_phone}}','amount_mode':'XAF','amount_xaf':'1000','wallet_source':'lightning'},pre=MOBILE_WRITE,note='Optional. Requires Lightning to be enabled and the developer API key to be correctly bound to the configured Lightning network.'),
    req('List Mobile Money payouts','GET','/api/v1/mobile-money/payouts',query=[('per_page','20')]),
    req('Get Mobile Money payout by ID','GET','/api/v1/mobile-money/payouts/{{mobile_money_payout_id}}'),
    req('Get Mobile Money API request status','GET','/api/v1/mobile-money/requests/{{mobile_money_request_reference}}'),
    req('Authorize Mobile Money payout (LIVE PROVIDER ACTION)','POST','/api/v1/mobile-money/payouts/{{mobile_money_payout_id}}/authorize',body={'code':'{{totp_code}}'},pre=MOBILE_WRITE + r'''
if (pm.environment.get("allow_mobile_money_authorization") !== "true") throw new Error("Blocked: set allow_mobile_money_authorization=true only after confirming the provider sandbox, test number and test credentials. This endpoint can dispatch a payout.");''',note='HIGH RISK. May dispatch a CamPay payout. Only use when the CamPay account and credentials are confirmed to be provider sandbox, and the phone is a provider-issued test number. Never run against production credentials.'),
], 'Mobile Money is restricted to the Cameroon corridor. Quotes are not payouts. Do not authorize until CamPay sandbox credentials and test recipient are confirmed.'))

collection={
 'info':{'_postman_id':'a3c5fca2-6e3a-4db8-9b2c-6c9b9c8a5e31','name':'Afrik Wallet Core - Developer API v1','description':'Postman collection generated from the Afrik Wallet Core routes/api.php and API controllers. Defaults are safety-gated for sandbox use. Do not use live API keys, mainnet nodes, production provider credentials, or real customer funds. Financial actions require explicit environment flags.','schema':'https://schema.getpostman.com/json/collection/v2.1.0/collection.json'},
 'auth':{'type':'bearer','bearer':[{'key':'token','value':'{{api_key}}','type':'string'}]},
 'variable':[{'key':'base_url','value':'http://127.0.0.1:8000','type':'string'},{'key':'api_key','value':'','type':'string'},{'key':'bitcoin_network','value':'testnet4','type':'string'},{'key':'lightning_network','value':'','type':'string'},{'key':'allow_test_writes','value':'false','type':'string'},{'key':'allow_mobile_money_sandbox','value':'false','type':'string'},{'key':'allow_mobile_money_authorization','value':'false','type':'string'},{'key':'idempotency_key','value':'postman-test-0001','type':'string'},{'key':'deposit_id','value':'','type':'string'},{'key':'payment_reference','value':'POSTMAN-SANDBOX-001','type':'string'},{'key':'payment_request_uuid','value':'','type':'string'},{'key':'payout_id','value':'','type':'string'},{'key':'testnet_recipient_address','value':'','type':'string'},{'key':'totp_code','value':'','type':'string'},{'key':'lightning_invoice','value':'','type':'string'},{'key':'lightning_payment_id','value':'','type':'string'},{'key':'lightning_request_reference','value':'','type':'string'},{'key':'cameroon_test_phone','value':'','type':'string'},{'key':'mobile_money_payout_id','value':'','type':'string'},{'key':'mobile_money_request_reference','value':'','type':'string'}],
 'item':items
}

# Postman environment export v2
environment={'id':'b21f25c2-1a9a-4d10-ae1b-8c9a32e1d2f0','name':'Afrik Wallet Core - Sandbox','values':[{'key':x['key'],'value':x['value'],'type':'default','enabled':True} for x in collection['variable']],'_postman_variable_scope':'environment','_postman_exported_at':'2026-12-07T00:00:00.000Z','_postman_exported_using':'ChatGPT'}
for filename,obj in [('Afrik-Wallet-Core-Developer-API.postman_collection.json',collection),('Afrik-Wallet-Core-Sandbox.postman_environment.json',environment)]:
    with open(os.path.join(base,filename),'w') as f: json.dump(obj,f,indent=2)

readme='''# Afrik Wallet Core Postman Pack\n\n## Files\n- `Afrik-Wallet-Core-Developer-API.postman_collection.json`: API v1 requests grouped by capability.\n- `Afrik-Wallet-Core-Sandbox.postman_environment.json`: safe placeholder environment.\n\n## Import\n1. In Postman, select **Import**.\n2. Import both JSON files.\n3. Select the `Afrik Wallet Core - Sandbox` environment.\n4. Set `base_url` to the local or isolated sandbox deployment URL.\n5. Set `api_key` to a sandbox secret beginning `afrik_test_sk_`. Never paste a live key into this environment.\n6. Keep all `allow_*` variables set to `false` initially.\n\n## Provision a sandbox API key\nOn the isolated test deployment, ensure the user exists, has verified email, completed profile, enabled 2FA, and Developer Mode is active. Then provision only the scopes needed for the tests:\n\n```bash\nphp artisan afrik:developer:activate USER_ID\nphp artisan afrik:developer-key:create USER_ID "Postman sandbox" \\\n  wallet:read wallet:receive transactions:read deposits:read \\\n  requests:read usage:read payment_requests:read payment_requests:write \\\n  payouts:read payouts:write lightning:read lightning:receive lightning:pay \\\n  mobile_money:quote mobile_money:read mobile_money:authorize --expires=90\n```\n\nCopy the secret once into Postman. It is not retrievable later. Do not share it in chat or commit it.\n\n## Recommended test order\n1. `00 - Authentication and account`: run `Get developer account context`, then the missing-key negative test.\n2. `01 - Wallet and read-only data`: run read-only requests first. Set `deposit_id` only if a deposit exists.\n3. Confirm the deployment's Bitcoin Core node is testnet4, the key is sandbox, and the address service is available. Then set `allow_test_writes=true` for address/payment-request creation.\n4. For Bitcoin payout creation, use a valid testnet4 recipient address and a tiny test amount. Do not authorize until you have confirmed payout workers and node configuration are isolated from mainnet.\n5. For Lightning, set `lightning_network=testnet4` and only enable writes after verifying the actual LND network. Never rely on the variable alone; verify LND configuration independently.\n6. For Mobile Money, use provider-issued sandbox credentials and a provider-issued test number. Set `allow_mobile_money_sandbox=true` only after verifying the provider account is sandbox.\n7. Mobile Money authorization is a separate provider action. Set `allow_mobile_money_authorization=true` only when the provider has confirmed sandbox mode and the payout is a test transaction.\n\n## Safety gates\n- Mutating requests are blocked unless `allow_test_writes=true`, `bitcoin_network=testnet4`, and the API key starts `afrik_test_sk_`.\n- Lightning write requests additionally require `lightning_network=testnet4`. Confirm the actual LND network separately.\n- Mobile Money write requests additionally require `allow_mobile_money_sandbox=true`. Authorization additionally requires `allow_mobile_money_authorization=true`.\n- These checks are Postman safeguards, not a substitute for verifying server-side configuration.\n- Never point the environment at production. Never use a live API key, mainnet wallet, real phone number, or production CamPay credentials.\n- If a financial request returns an uncertain/503 result, do not generate a new idempotency key or blindly retry. Reconcile the original request using its reference and retry only with the same `Idempotency-Key` where the API instructs.\n- The CamPay webhook is intentionally not included as an ordinary request. It requires provider-specific verification and should be tested using the provider's signed sandbox callback mechanism.\n\n## Important API behavior\n- All developer routes use `Authorization: Bearer <secret API key>`.\n- All routes are under `/api/v1`, except the provider webhook.\n- Payment requests, Bitcoin payouts, Lightning invoices/payments, and Mobile Money quotes use `Idempotency-Key`. Keep the same key when retrying the same logical operation.\n- Outgoing Bitcoin and Lightning operations separate preparation from authorization.\n- A successful HTTP response is not proof of external settlement. Query status and rely on reconciliation.\n- The Mobile Money API currently supports the Cameroon XAF corridor and `MTN` or `ORANGE`. The API quote endpoint uses internal wallet funding. `funding_source` is prohibited in the request.\n\n## Scope coverage\nThe collection follows the API routes in `routes/api.php`: account context, wallet, balance, receiving address, transactions, deposits, request logs, usage, payment requests, Bitcoin payouts, Lightning, and Cameroon Mobile Money. The CamPay provider webhook is excluded from normal bearer-key testing.\n'''
with open(os.path.join(base,'README.md'),'w') as f:f.write(readme)
print('Created collection with',sum(len(f['item']) for f in items),'requests in',len(items),'folders')
