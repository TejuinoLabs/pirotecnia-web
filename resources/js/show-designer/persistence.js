import {clone} from './state.js';
export class DraftSession {
    constructor(api,storage,key,initial){Object.assign(this,{api,storage,key,id:initial.id,revision:initial.revision,pending:null,lastSaved:JSON.stringify(initial.document)});}
    persist(document){this.storage.setItem(this.key,JSON.stringify({document,revision:this.revision,pending:this.pending,lastSaved:this.lastSaved}));}
    recover(){let value;try{value=JSON.parse(this.storage.getItem(this.key)||'null');}catch{return null;}if(!value?.document?.settings||!Array.isArray(value.document.items)||!Array.isArray(value.document.tracks))return null;this.revision=value.revision;this.pending=value.pending;this.lastSaved=value.lastSaved||this.lastSaved;return value.document;}
    async save(current,thumbnail){this.pending??={request_id:crypto.randomUUID(),expected_revision:this.revision,document:clone(current()),...(thumbnail?{thumbnail}:{})};this.persist(current());const sent=this.pending;const result=await this.api('/designs/'+this.id,'PUT',sent);this.revision=result.revision;this.lastSaved=JSON.stringify(sent.document);this.pending=null;this.persist(current());return result;}
    dirty(document){return !!this.pending||JSON.stringify(document)!==this.lastSaved;}
    discard(initial){this.revision=initial.revision;this.pending=null;this.lastSaved=JSON.stringify(initial.document);this.storage.removeItem(this.key);}
}
