import {test} from 'node:test';
import assert from 'node:assert/strict';
import {accessHeaders,accessStorageContext} from '../../resources/js/access-context.js';
const documentFor=values=>({querySelector:selector=>({content:values[selector.match(/name="([^"]+)"/)[1]]})});
test('page transport freezes owner context and revision without credentials',()=>{
 const first=documentFor({'access-user':'7','access-context':'warehouse:2','access-revision':'one'});
 const next=documentFor({'access-user':'8','access-context':'global','access-revision':'two'});
 assert.deepEqual(accessHeaders(first),{'X-Access-User':'7','X-Access-Context':'warehouse:2','X-Access-Revision':'one'});
 assert.equal(accessStorageContext(first),':context:warehouse:2');
 assert.equal(accessStorageContext(next),'');
 assert.notDeepEqual(accessHeaders(first),accessHeaders(next));
 assert.deepEqual(accessHeaders(undefined),{});
});
