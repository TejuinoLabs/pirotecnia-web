import assert from 'node:assert/strict';
import test from 'node:test';
import {productContentEditor} from '../../resources/js/product-content-editor.js';
const editor=()=>Object.assign(productContentEditor(), {sections:{general:{name:'Producto'},multimedia:{items:[],presentations:[]}},context:{can_media_library:true},locked:false,error:'',$nextTick:fn=>fn(),$refs:{}});
test('library reuse chooses one cover per presentation and removing it promotes the next photo',()=>{
    const m=editor();m.chooseContentAsset({id:'asset-1',image:'/library/1'});m.addContentPhoto({admin_media_id:'2',image:'/image/2'});
    m.mediaScope='10';m.addContentPhoto({admin_media_id:'3',image:'/image/3'});
    assert.equal(m.contentCover().admin_media_id,'3');m.mediaScope='';
    assert.equal(m.contentCover().asset_id,'asset-1');m.removeContentMedia(m.contentCover());
    assert.equal(m.contentCover().admin_media_id,'2');assert.equal(m.sections.multimedia.items[1].is_cover,true);
});
test('accessible reorder preserves identities and cannot move a resource to another presentation',()=>{
    const m=editor();for(const id of ['1','2','3'])m.addContentPhoto({admin_media_id:id,image:'/image/'+id});
    const [one,two,three]=m.contentRows();m.moveContentMedia(three,-1);assert.deepEqual(m.contentRows(),[one,three,two]);
    m.mediaScope='10';m.addContentPhoto({admin_media_id:'4',image:'/image/4'});m.dropContentMedia(one,m.contentRows()[0]);
    assert.equal(m.sections.multimedia.items[0],one);
});
test('upload response loss retains the UUID for retry and appends each successful image only once',async()=>{
    const m=editor();let calls=0;const ids=[];m.api=async(path,method,body)=>{ids.push(body.get('upload_id'));if(++calls===1)throw Error('Conexión');return{id:'media',url:'/image/media'};};
    await m.uploadContentFiles([new File(['image'],'foto.png',{type:'image/png'})]);
    assert.equal(m.sections.multimedia.items.length,0);assert.equal(m.mediaBusy,false);
    await m.retryContentUploads();await m.retryContentUploads();assert.equal(ids[0],ids[1]);assert.equal(calls,2);assert.equal(m.contentRows().length,1);
    assert.equal(m.contentRows()[0].is_public,false);assert.equal(m.contentRows()[0].rights_confirmed,false);
});
test('late video validation never replaces a newer link preview',async()=>{
    const m=editor();let resolve;m.videoForm={url:'https://vimeo.com/12345678'};m.api=()=>new Promise(ok=>resolve=ok);
    const pending=m.previewContentVideo();m.videoForm.url='javascript:bad';++m.videoGeneration;
    resolve({url:'https://vimeo.com/12345678',provider:'vimeo',embed:'https://player.vimeo.com/video/12345678'});await pending;
    assert.equal(m.videoPreview,null);m.saveContentVideo();assert.equal(m.contentRows().length,0);
});
test('changing a video preserves its identity and revokes its previous rights confirmation',()=>{
    const m=editor();const row={id:9,title:'Anterior',video_url:'https://vimeo.com/12345678',is_public:true,rights_confirmed:true,presentation_id:null};m.sections.multimedia.items=[row];
    m.editContentVideo(row);m.videoForm.title='Nuevo';m.videoPreview={url:'https://vimeo.com/87654321',provider:'vimeo',embed:'https://player.vimeo.com/video/87654321'};m.saveContentVideo();
    assert.equal(m.contentRows().length,1);assert.equal(row.id,9);assert.equal(row.title,'Nuevo');assert.equal(row.rights_confirmed,false);
});
