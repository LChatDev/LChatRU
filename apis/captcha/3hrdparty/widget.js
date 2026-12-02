/* Include this widget on your own site. API secrets belong on your server only. */
(()=>{'use strict';const script=document.currentScript;const base=new URL('./',script.src);
window.LChatCaptcha={mount(container,{createUrl,csrfToken=''}){
 const root=typeof container==='string'?document.querySelector(container):container;if(!root)throw new Error('CAPTCHA container missing');
 const url=new URL(createUrl,location.href);if(url.origin!==location.origin)throw new Error('createUrl must be your own server endpoint');
 const frame=document.createElement('iframe');frame.title='LChat CAPTCHA';frame.width='340';frame.height='160';frame.style='border:0;max-width:100%;border-radius:12px';frame.sandbox='allow-same-origin';
 const id=document.createElement('input');id.type='hidden';id.name='captcha_id';
 const answer=document.createElement('input');answer.name='captcha_answer';answer.required=true;answer.autocomplete='off';answer.spellcheck=false;answer.placeholder='6 букв / letters';answer.setAttribute('aria-label','Буквы с картинки / Letters in the image');answer.maxLength=32;
 const refresh=document.createElement('button');refresh.type='button';refresh.textContent='↻';refresh.setAttribute('aria-label','Обновить каптчу / Refresh CAPTCHA');
 const status=document.createElement('span');status.setAttribute('role','status');root.append(frame,id,answer,refresh,status);let timer;
 async function renew(){refresh.disabled=true;const previous=id.value;id.value='';answer.value='';status.textContent='…';clearTimeout(timer);try{
  const headers={'Content-Type':'application/json'};if(csrfToken)headers['X-CSRF-Token']=csrfToken;
  const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',headers,body:JSON.stringify({previous_id:previous})});const data=await response.json();if(!response.ok||typeof data.captcha_id!=='string'||!/^\d{30}$/.test(data.captcha_id))throw new Error('CAPTCHA unavailable');
  id.value=data.captcha_id;const view=new URL('view.php',base);view.searchParams.set('id',id.value);frame.src=view.href;status.textContent='';timer=setTimeout(renew,600000);
 }catch(error){status.textContent=error.message;}finally{refresh.disabled=false;}}
 refresh.onclick=renew;renew();return{refresh:renew,destroy(){clearTimeout(timer);root.replaceChildren();}};
}};})();
