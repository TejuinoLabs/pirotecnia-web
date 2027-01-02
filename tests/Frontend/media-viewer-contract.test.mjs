import {test} from 'node:test';
import assert from 'node:assert/strict';
import {mediaItem,resolveVideo,safeUrl} from '../../resources/js/media-viewer/contract.js';
globalThis.location={href:'https://example.test/catalogo',origin:'https://example.test'};
globalThis.document={querySelector:()=>({content:'["media.example.test"]'})};
test('protocols, credentials and executable markup are rejected',()=>{
 for(const value of ['javascript:alert(1)','data:text/html,test','https://user:secret@example.test/a','https://evil.test/<iframe>','http://other.test/video.mp4'])assert.equal(safeUrl(value),null);
 assert.equal(safeUrl('/private/asset').origin,location.origin);
});
test('only the canonical YouTube and Vimeo players may be embedded',()=>{
 const youtube={provider:'youtube',url:'https://www.youtube.com/watch?v=abcdefghijk',embed:'https://www.youtube-nocookie.com/embed/abcdefghijk'};
 assert.ok(resolveVideo(youtube));assert.equal(resolveVideo({...youtube,embed:'https://evil.test/embed/abcdefghijk'}),null);assert.equal(resolveVideo({...youtube,embed:'https://www.youtube-nocookie.com.evil.test/embed/abcdefghijk'}),null);
 assert.ok(resolveVideo({provider:'vimeo',url:'https://vimeo.com/12345678',embed:'https://player.vimeo.com/video/12345678'}));
});
test('files use same-origin authorized routes or configured HTTPS hosts',()=>{
 assert.ok(resolveVideo({provider:'file',url:'/experiencias/videos/asset',embed:'/experiencias/videos/asset'}));
 assert.ok(resolveVideo({provider:'file',url:'https://media.example.test/video.mp4',embed:'https://media.example.test/video.mp4'}));
 assert.equal(resolveVideo({provider:'file',url:'https://evil.test/video.mp4',embed:'https://evil.test/video.mp4'}),null);
 assert.equal(resolveVideo({provider:'file',url:'https://media.example.test/html',embed:'https://media.example.test/html'}),null);
});
test('sharing pages remain external links and never become arbitrary frames',()=>{
 const v=resolveVideo({provider:'external',url:'https://photos.app.goo.gl/abcdefghijk',embed:'https://evil.test/embed'});assert.equal(v.embed,null);
 assert.equal(resolveVideo({provider:'external',url:'https://evil.test/video'}),null);
});
test('dimensions preserve vertical, square, horizontal and nonstandard proportions',()=>{
 for(const[width,height]of[[360,640],[640,360],[480,480],[640,480],[500,1200]])assert.equal(mediaItem({image:'/a',width,height}).ratio,width/height);
 assert.equal(mediaItem({image:'/a',width:NaN,height:-4,aspect_ratio:Infinity}).ratio,null);
 assert.equal(mediaItem({image:'/a',aspect_ratio:1000}).ratio,null);
});
test('unknown dimensions and unavailable resources have explicit read-only states',()=>{
 const item=mediaItem({id:2,image:'/a',available:false});assert.equal(item.available,false);assert.equal(item.width,null);assert.equal(item.ratio,null);
 assert.equal(mediaItem({kind:'video',video:{provider:'file',url:'javascript:bad',embed:'javascript:bad'}}).video,null);
});
test('private metadata and rights evidence are not copied into the viewer contract',()=>{
 const item=mediaItem({image:'/photo',title:'Foto',rights_evidence:'private',token:'secret',cost_cents:100});
 for(const key of ['rights_evidence','token','cost_cents'])assert.equal(key in item,false);
});

test('local upload previews accept only same-origin blob URLs in their explicit private context',()=>{
 const url='blob:https://example.test/8a30ee09-e090-4024-8a5a-e3c00987c0cd';assert.equal(safeUrl(url),null);assert.equal(mediaItem({local_preview:true,image:url}).src,url);assert.ok(mediaItem({local_preview:true,video:{provider:'file',url,embed:url}}).video);assert.equal(mediaItem({local_preview:true,image:'blob:https://evil.test/123'}).src,null);
});
