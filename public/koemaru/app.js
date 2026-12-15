'use strict';
const $ = (s, root = document) => root.querySelector(s);
const csrf = $('meta[name="csrf-token"]').content;
async function api(action, data={}) {
  let response;
  try { response=await fetch(location.pathname, {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action,csrf,...data})}); }
  catch (_) { throw new Error('通信できませんでした。接続を確認してください。'); }
  let body; try { body=await response.json(); } catch (_) { throw new Error('サーバーからの返事を読み取れませんでした。'); }
  if (!response.ok || !body.ok) throw new Error(body.error || 'もう一度お試しください。');
  return body;
}
function text(tag, value, className) { const n=document.createElement(tag); n.textContent=value; if (className) n.className=className; return n; }
function showError(el, error) { el.textContent=error.message || 'エラーが発生しました。'; }
function setBusy(button, busy, label='') { if (!button) return; if (busy) { button.dataset.original=button.textContent; button.disabled=true; button.textContent=label||'ちょっと待ってね…'; } else { button.disabled=false; button.textContent=button.dataset.original||button.textContent; } }
const loginForm=$('#login-form');
if (loginForm) loginForm.addEventListener('submit',async e=>{ e.preventDefault(); const b=$('button',loginForm), out=$('#login-error'); out.textContent=''; setBusy(b,true); try { await api('login',{password:$('#site-pass').value}); location.reload(); } catch(err){showError(out,err);setBusy(b,false);} });
if(document.body.dataset.authorized==='1') {
  let messages=[];
  const chat=$('#conversation'), err=$('#chat-error');
  const viewIds=['chat-view','review-view','thanks-view','ticket-view','admin-view'];
  function view(id){ for(const v of viewIds) document.getElementById(v).hidden=(v!==id); window.scrollTo({top:0,behavior:'auto'}); }
  function addMessage(role,value){ const wrap=text('div','',`message ${role}`); const bubble=text('div',value,'bubble'); wrap.appendChild(bubble); wrap.appendChild(text('span',role==='assistant'?'こえまる':'あなた')); const hint=$('.prompt-hint',chat); if(hint) hint.remove(); chat.appendChild(wrap); chat.scrollTop=chat.scrollHeight; }
  if (document.body.dataset.demo==='1') $('#demo-banner').hidden=false;
  $('#chat-form').addEventListener('submit',async e=>{
    e.preventDefault(); err.textContent=''; const input=$('#message'), value=input.value.trim(); if(!value) return;
    if(messages.length>=18){err.textContent='ここまでのお話を、いったんまとめてみよう。';return;}
    input.value=''; messages.push({role:'user',content:value}); addMessage('user',value);
    const button=$('.send'); setBusy(button,true,'…'); $('#summarize').disabled=true;
    try { const res=await api('chat',{messages}); messages.push({role:'assistant',content:res.text}); addMessage('assistant',res.text); }
    catch(e) { showError(err,e); }
    finally { setBusy(button,false); $('#summarize').disabled=false; input.focus(); }
  });
  $('#summarize').addEventListener('click',async e=>{ err.textContent=''; if(!messages.some(m=>m.role==='user')){err.textContent='まずは、ひとこと聞かせてね。';$('#message').focus();return;} const b=e.currentTarget; setBusy(b,true); $('.send').disabled=true; try{ const res=await api('summary',{messages}); $('#summary-text').value=res.text; view('review-view'); $('#summary-text').focus(); }catch(e){showError(err,e);}finally{setBusy(b,false);$('.send').disabled=false;} });
  $('#back-chat').addEventListener('click',()=>view('chat-view'));
  $('#save').addEventListener('click',async e=>{ const b=e.currentTarget,out=$('#review-error'),value=$('#summary-text').value.trim(); out.textContent=''; if(!value){out.textContent='届けたい内容を入力してね。';return;} setBusy(b,true);try{const res=await api('save',{text:value});const url=new URL(location.pathname,location.origin);url.searchParams.set('ticket',res.token);$('#ticket-link').textContent=url.href;$('#ticket-link').href=url.href;$('#check-ticket').href=url.href;view('thanks-view');}catch(e){showError(out,e);}finally{setBusy(b,false);} });
  $('#copy-link').addEventListener('click',async()=>{const out=$('#copy-result'); try{await navigator.clipboard.writeText($('#ticket-link').href);out.textContent='コピーしました！';}catch(_){out.textContent='リンクを長押し、または右クリックでコピーしてね。';}});
  async function loadTicket(token){view('ticket-view');const box=$('#ticket-content');box.replaceChildren(text('p','読み込んでいます…'));try{const {item}=await api('ticket',{token});box.replaceChildren();const card=text('div','','result-card');card.appendChild(text('p','あなたが届けた声','result-label'));card.appendChild(text('p',item.text,'result-text'));card.appendChild(text('p','いまの状況','result-label'));card.appendChild(text('span',item.status,'status'));card.appendChild(text('p','運営からのお知らせ','result-label'));card.appendChild(text('p',item.comment||'まだお知らせはありません。','result-text'));box.appendChild(card);}catch(e){box.replaceChildren(text('p',e.message,'error'));}}
  $('#admin-open').addEventListener('click',()=>view('admin-view'));
  async function loadAdmin(){ const list=$('#admin-list'); list.replaceChildren(text('p','読み込んでいます…'));try{ const {items}=await api('admin_list'); list.replaceChildren(); if(!items.length){list.appendChild(text('p','まだ届いた声はありません。','note'));return;} items.forEach(item=>{const card=text('article','','admin-card'); card.appendChild(text('p',item.text,'result-text')); const label=text('label','状況','field-label'); const select=document.createElement('select'); ['受付','検討中','対応予定','改善済み'].forEach(s=>{const o=text('option',s);o.value=s;select.appendChild(o)});select.value=item.status;label.appendChild(select);card.appendChild(label);const cl=text('label','運営からのお知らせ','field-label');const comment=document.createElement('textarea');comment.rows=3;comment.maxLength=900;comment.value=item.comment;cl.appendChild(comment);card.appendChild(cl);const b=text('button','変更を保存','button primary');b.type='button';const result=text('p','','note');b.addEventListener('click',async()=>{result.textContent='';setBusy(b,true);try{await api('admin_update',{token:item.token,status:select.value,comment:comment.value});result.textContent='保存しました。';}catch(e){result.textContent=e.message;}finally{setBusy(b,false);}});card.append(b,result);list.appendChild(card);});}catch(e){list.replaceChildren(text('p',e.message,'error'));}}
  $('#admin-login').addEventListener('submit',async e=>{e.preventDefault();const b=$('button',e.currentTarget),out=$('#admin-error');out.textContent='';setBusy(b,true);try{await api('admin_login',{password:$('#admin-password').value});$('#admin-password').value='';$('#admin-login').hidden=true;await loadAdmin();}catch(e){showError(out,e);}finally{setBusy(b,false);}});
  const token=new URL(location.href).searchParams.get('ticket');if(token)loadTicket(token);
}
