/* CAPTCHA images and answers are never cached. No answer is sent by the server. */
(()=>{'use strict';
const en=document.documentElement.lang==='en';
const t=(ru,enText)=>en?enText:ru;
const widgets=new WeakMap();
function mount(form,purpose,anchor){
 const box=document.createElement('div');box.className='lchat-captcha';
 const label=document.createElement('label');label.textContent=t('Буквы с картинки','Letters in the image');
 const row=document.createElement('div');row.className='captcha-row';
 const img=document.createElement('img');img.alt=t('Каптча: шесть латинских букв','CAPTCHA: six Latin letters');img.width=320;img.height=96;
 const refresh=document.createElement('button');refresh.type='button';refresh.className='captcha-refresh';refresh.textContent='↻';refresh.title=refresh.ariaLabel=t('Другая картинка','New image');
 const id=document.createElement('input');id.type='hidden';id.name='captcha_id';
 const input=document.createElement('input');input.className='captcha-answer';input.name='captcha_answer';input.required=true;input.maxLength=32;input.minLength=6;input.pattern='[A-Za-zА-Яа-яЁё]{6}';input.autocomplete='off';input.spellcheck=false;input.autocapitalize='characters';input.setAttribute('aria-label',label.textContent);input.placeholder='ABCDEF';
 input.addEventListener('input',()=>{input.value=input.value.replace(/[\s\u200B-\u200D\uFEFF]+/gu,'');});
 const status=document.createElement('span');status.className='captcha-status';status.setAttribute('role','status');
 const credit=document.createElement('span');credit.className='captcha-status';credit.hidden=true;
 row.append(img,refresh);label.append(input);box.append(row,label,id,status,credit);form.insertBefore(box,anchor||form.querySelector('[type=submit]'));
 let generation=0,timer,pending=false,expiresAt=0;
 async function renew(){
  const csrf=window.LChat?.getCsrf?.()||form.elements.csrf?.value;
  if(!csrf)return;
  const version=++generation,previous=id.value;clearTimeout(timer);id.value='';input.value='';pending=true;refresh.disabled=true;box.setAttribute('aria-busy','true');status.textContent=t('Загрузка картинки…','Loading image…');
  try{
   const response=await fetch('api.php?action=captcha.new',{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({purpose,previous,supports_cyrillic:true})});
   const data=await response.json();if(!response.ok)throw new Error(data.error||t('Не удалось загрузить каптчу','Could not load CAPTCHA'));
   if(version!==generation)return;img.src=data.image;id.value=data.id;
   const cyrillic=data.alphabet==='cyrillic';img.alt=cyrillic?t('Каптча: шесть русских букв','CAPTCHA: six Cyrillic letters'):t('Каптча: шесть латинских букв','CAPTCHA: six Latin letters');
   input.placeholder=cyrillic?'БГДЖЗЛ':'ABCDEF';status.textContent=cyrillic?t('6 русских букв · регистр не важен','6 Cyrillic letters · case insensitive'):t('6 латинских букв · регистр не важен','6 Latin letters · case insensitive');
   credit.textContent=(data.credits||[]).join(' · ');credit.hidden=!credit.textContent;
   expiresAt=Date.now()+data.expires_in*1000;
   timer=setTimeout(()=>{id.value='';renew();},data.expires_in*1000);
  }catch(error){if(version===generation){img.removeAttribute('src');status.textContent=error.message;}}
  finally{if(version===generation){pending=false;refresh.disabled=false;box.removeAttribute('aria-busy');}}
 }
 refresh.addEventListener('click',()=>renew());
 document.addEventListener('visibilitychange',()=>{if(!document.hidden&&id.value&&expiresAt<=Date.now())renew();});
 form.addEventListener('submit',e=>{if(pending||!id.value){e.preventDefault();e.stopImmediatePropagation();status.textContent=t('Сначала обновите картинку кнопкой ↻','First refresh the image with ↻');}},true);
 const widget={renew,setPurpose(value){if(value!==purpose){purpose=value;renew();}},clear(){generation++;clearTimeout(timer);id.value='';}};widgets.set(form,widget);return widget;
}
const auth=document.getElementById('auth-form');
if(auth){
 const widget=mount(auth,document.getElementById('register-fields').hidden?'login':'register',document.getElementById('auth-error'));
 document.addEventListener('lchat-user-ready',e=>{if(!e.detail.user)widget.renew();else widget.clear();});
 document.addEventListener('lchat-auth-mode',e=>widget.setPurpose(e.detail));
 document.addEventListener('lchat-auth-complete',()=>{if(!window.LChat?.getUser())widget.renew();});
 if(window.LChat?.getCsrf?.()&&!window.LChat.getUser())widget.renew();
 const link=document.createElement('button');link.type='button';link.className='captcha-resend-link';link.textContent=t('Не пришло письмо? Отправить повторно','No email? Resend confirmation');auth.after(link);
 const dialog=document.createElement('dialog');dialog.className='captcha-dialog';
 const form=document.createElement('form');const close=document.createElement('button');close.type='button';close.className='captcha-close';close.textContent=t('Закрыть ×','Close ×');close.onclick=()=>dialog.close();
 const title=document.createElement('h2');title.textContent=t('Подтверждение email','Confirm email');
 const email=document.createElement('input');email.type='email';email.name='email';email.required=true;email.maxLength=190;email.autocomplete='email';email.placeholder='you@example.com';email.ariaLabel='Email';
 const submit=document.createElement('button');submit.type='submit';submit.textContent=t('Отправить письмо','Send email');
 const notice=document.createElement('p');notice.setAttribute('role','status');form.append(close,title,email,submit,notice);dialog.append(form);document.body.append(dialog);
 const resend=mount(form,'email_resend',submit);
 link.onclick=()=>{email.value=auth.elements.email.value||((auth.elements.login.value||'').includes('@')?auth.elements.login.value:'');notice.textContent='';dialog.showModal();resend.renew();};
 dialog.addEventListener('close',()=>resend.clear());
 form.addEventListener('submit',async e=>{e.preventDefault();submit.disabled=true;try{await window.LChat.api('registration.resend',Object.fromEntries(new FormData(form)),true);notice.textContent=t('Если есть неподтверждённая регистрация, письмо отправлено. Проверьте «Спам».','If registration is pending, an email was sent. Check your spam folder.');}catch(error){notice.textContent=error.message;}finally{submit.disabled=false;resend.renew();}});
}
const recovery=document.getElementById('request-form');if(recovery){const widget=mount(recovery,'password_reset');widget.renew();}
})();
