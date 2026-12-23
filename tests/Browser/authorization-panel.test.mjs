import test from 'node:test';
import assert from 'node:assert/strict';
import {authorizationPanel} from '../../resources/js/authorization-panel.js';
const model = () => {
    const model = authorizationPanel();
    model.data = {can_assign: true, can_link_customers: false, permissions: [], roles: [], employees: [], customers: [], locations: []};
    model.user = {id: 2, name: 'Ficticio', email: 'fake@example.test', phone: '3125550000', status: 'active', employee_id: null, reason: 'Prueba ficticia', assignments: [], grants: [], revoke: [], denials: [], activate_scoped: true};
    model.load = async () => {};
    return model;
};
test('lost confirmation retries exactly the reviewed payload and nonce', async () => {
    const state = model(); state.review = {review_token: 'sealed-review', payload: state.payload()}; let first;
    state.api = async (path, method, payload) => {first = structuredClone(payload); throw Error('Sin red');};
    await state.saveUser(); assert.ok(state.pending); assert.match(state.error, /Reintenta/);
    state.user.name = 'Valor nuevo que no debe enviarse';
    state.api = async (path, method, payload) => {assert.deepEqual(payload, first); return {id: 2, replayed: true};};
    await state.saveUser(); assert.equal(state.pending, null); assert.equal(state.user, null);
});
test('stale review preserves inputs and requires a new review', async () => {
    const state = model(); state.review = {review_token: 'expired', payload: state.payload()};
    state.api = async () => {const error = Error('Revisa nuevamente'); error.status = 409; throw error;};
    await state.saveUser(); assert.equal(state.user.name, 'Ficticio'); assert.equal(state.review, null); assert.equal(state.pending, null);
});
test('new concessions preserve request IDs and convert amounts to integer minor units', () => {
    const state = model(); state.addGrant('permission');
    Object.assign(state.user.grants[0], {permission: 'sales.price.override', scope_type: 'sale_location', scope_id: 7, has_discount: true, discount_percent: 12.34, has_amount: true, amount: 90.25});
    const [grant] = state.payload().grants;
    assert.deepEqual(grant.limits, {discount_bps: 1234, amount_cents: 9025});
    assert.equal(grant.request_id, state.payload().grants[0].request_id);
    assert.equal(grant.scope_id, 7); assert.equal(grant.role_id, undefined);
});
test('revocation marks one grant without removing another grant with the same numeric ID', () => {
    const state = model(); const role = {id: 1, kind: 'role'}, permission = {id: 1, kind: 'permission'};
    state.toggleRevoke(role); assert.equal(state.willRevoke(role), true); assert.equal(state.willRevoke(permission), false);
    state.toggleRevoke(role); assert.deepEqual(state.payload().revoke, []);
});
test('a slower old search cannot overwrite the most recent result', async () => {
    const state = model(); delete state.load; state.load = authorizationPanel().load; let resolveOld;
    state.api = async path => path.includes('old') ? new Promise(resolve => {resolveOld = resolve;}) : {users: {data: [{name: 'Latest'}]}};
    state.q = 'old'; const old = state.load(); state.q = 'new'; await state.load(); resolveOld({users: {data: [{name: 'Old'}]}}); await old;
    assert.equal(state.data.users.data[0].name, 'Latest');
});
test('explicit employee selection rejects an existing account instead of duplicating it', () => {
    const state = model(); state.user.id = undefined; state.data.employees = [{id: 10, user_id: 8, name: 'Otro'}]; state.user.employee_id = 10;
    state.chooseEmployee(); assert.equal(state.user.employee_id, null); assert.match(state.error, /ya tiene cuenta/);
});
test('view-only editors never submit grants or commercial links', () => {
    const state = model(); state.data.can_assign = false; state.user.grants = [{kind: 'role', role_id: 1}]; state.user.client_id = 42;
    const payload = state.payload(); assert.equal(payload.grants, undefined); assert.equal(payload.client_id, undefined); assert.equal(payload.denials, undefined);
});
test('role confirmation uses a frozen review rather than subsequent local edits', async () => {
    const state = model(); state.role = {name: 'reader', permissions: ['products.view'], reason: 'Motivo válido'}; state.previewRole(); state.role.permissions.push('platform.admin');
    state.api = async (path, method, body) => {assert.deepEqual(body.permissions, ['products.view']); return {};};
    await state.saveRole(); assert.equal(state.role, null);
});

test('batch role selection prepares multiple grants without replacing active roles or scopes', () => {
    const state=model();
    state.data.roles=[{id:1,name:'warehouse',active:true,grant_permissions:['inventory.view']},{id:2,name:'technician',active:true,grant_permissions:['mobile.receive']}];
    state.user.assignments=[{id:8,kind:'role',role_id:1,scope_type:'warehouse',scope_id:7,valid_now:true}];
    state.selectedRoleIds=['1','2','2'];
    state.addSelectedRoles();
    assert.deepEqual(state.user.grants.map(g=>g.role_id),[1,2]);
    assert.equal(state.user.assignments[0].scope_id,7);
    state.user.grants[0].scope_type='warehouse';state.user.grants[0].scope_id=9;
    const ids=state.user.grants.map(g=>g.request_id);
    state.selectedRoleIds=['1','2'];state.addSelectedRoles();
    assert.deepEqual(state.payload().grants.map(g=>g.request_id),ids);
    assert.equal(state.payload().grants[0].scope_id,9);
});
test('batch selector excludes reserved and inactive roles and cannot run while saving or read-only',()=>{
    const state=model();
    state.data.roles=[{id:1,active:true,grant_permissions:['platform.admin']},{id:2,active:false,grant_permissions:['inventory.view']},{id:3,active:true,grant_permissions:['mobile.receive']}];
    state.selectedRoleIds=[1,2,3];state.data.can_assign=false;state.addSelectedRoles();assert.equal(state.user.grants.length,0);
    state.data.can_assign=true;state.pending={};state.addSelectedRoles();assert.equal(state.user.grants.length,0);
    state.pending=null;state.addSelectedRoles();assert.deepEqual(state.user.grants.map(g=>g.role_id),[3]);
});
test('role inspection shows grant permissions rather than unrelated profile permissions',()=>{
    const state=model();state.data.roles=[{id:2,grant_permissions:['inventory.view'],permissions:['platform.admin']}];
    state.data.permissions=[{name:'inventory.view',module:'inventory'},{name:'platform.admin',module:'platform'}];
    state.inspectedRoleId='2';assert.deepEqual(state.inspectedPermissions().map(p=>p.name),['inventory.view']);
});
