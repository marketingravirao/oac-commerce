const assert = require('node:assert/strict');
const puppeteer = require('puppeteer-core');
const {execFileSync} = require('node:child_process');
(async () => {
 const browser=await puppeteer.launch({headless:true,executablePath:process.env.OAC_CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe'});
 try {
  const page=await browser.newPage();
  page.setDefaultTimeout(4000);
  await page.setRequestInterception(true);
  page.on('request',r=>r.abort());
  for(const view of ['login','register','account','courses','orders','profile','cart']){
   const html=execFileSync('php',['tests/home-fixture.php',view],{encoding:'utf8'});
   assert(!/Warning:|Fatal error:/.test(html),html.slice(0,100));
   await page.setContent('<!doctype html><meta charset="utf-8">'+html);
   for(const path of ['theme.css','account.css']) await page.addStyleTag({path:'../oac-theme/assets/css/'+path});
   assert(await page.$('main h1'));
   await page.addStyleTag({content:'* { transition:none!important }'});
   if(view==='account')assert(await page.$('.oac-study'));
   if(view==='profile'){
    await page.evaluate(()=>{
     window.oacAuth={authenticated:true};
     window.sent=[];
     window.fetch=async(_,args)=>{if(args.body.get('action')==='oac_account')window.sent.push(Object.fromEntries(args.body));return {ok:true,json:async()=>({name:args.body.get('name'),profile_complete:true})}};
    });
    await page.addScriptTag({path:'../oac-theme/assets/js/customer-auth.js'});
    await page.$eval('[data-oac-profile] [name=name]', input => input.value='Ananya Rao');
    await page.click('[data-oac-profile] button[type=submit]');
    assert.equal(await page.evaluate(()=>window.sent.length),0,'required details block submission');
    await page.select('[data-oac-profile] [name=region]','Karnataka');
    await page.type('[data-oac-profile] [name=phone]','98765 43210');
    await page.click('[data-oac-profile] [name=terms]');
    await page.click('[data-oac-profile] button[type=submit]');
    await page.waitForSelector('[data-oac-profile] [role=status]:not(:empty)');
    assert.equal(await page.$eval('[data-customer-name]',el=>el.textContent),'Ananya Rao');
    const sent=await page.evaluate(()=>window.sent[0]);
    assert.deepEqual([sent.op,sent.country,sent.region,sent.phone,sent.terms,sent.marketing],['details','IN','Karnataka','98765 43210','1',undefined]);
    await page.select('[data-oac-profile] [name=country]','GB');
    assert(await page.$eval('[data-oac-region]',el=>el.hidden && !el.querySelector('select').required),'state hidden outside India');
   }
   if(view==='login'){
    // A new student verifies the code, then completes the details step with the new session's nonce.
    await page.evaluate(()=>{
     window.oacAuth={authenticated:false,nonce:'guest',loginUrl:'/login/',accountUrl:'/my-account/'};
     window.sent=[];
     window.fetch=async(_,args)=>{
      const op=args.body.get('op');
      window.sent.push({op,nonce:args.headers['X-OAC-Auth-Nonce'],fields:Object.fromEntries(args.body)});
      const replies={send:{message:'sent'},verify:{authenticated:true,profile_complete:false,nonce:'student'}};
      if(op==='details') return {ok:false,json:async()=>({error:'Enter a valid 10-digit Indian mobile number.'})};
      return {ok:true,json:async()=>replies[op]};
     };
    });
    await page.addScriptTag({path:'../oac-theme/assets/js/customer-auth.js'});
    await page.type('[data-oac-auth-send] [name=email]','new@example.test');
    await page.click('[data-oac-auth-send] button');
    await page.waitForFunction(()=>!document.querySelector('[data-oac-auth-verify] [name=code]').disabled);
    await page.type('[data-oac-auth-verify] [name=code]','123456');
    await page.click('[data-oac-auth-verify] button[type=submit]');
    await page.waitForSelector('[data-oac-auth-profile]:not([hidden])');
    assert(await page.$eval('[data-oac-auth-verify]',el=>el.hidden),'code step closed');
    assert.equal(await page.$eval('#oac-auth-title',el=>el.textContent),'Your details');
    await page.type('[data-oac-auth-profile] [name=name]','Ravi Kumar');
    await page.select('[data-oac-auth-profile] [name=region]','Delhi');
    await page.type('[data-oac-auth-profile] [name=phone]','1234 5678');
    await page.click('[data-oac-auth-profile] [name=terms]');
    await page.click('[data-oac-auth-profile] button[type=submit]');
    await page.waitForSelector('.oac-auth-modal__status.is-error');
    const last=await page.evaluate(()=>window.sent.at(-1));
    assert.equal(last.op,'details');
    assert.equal(last.nonce,'student','details step uses the signed-in nonce');
    assert(!await page.$eval('[data-oac-auth-profile] button[type=submit]',el=>el.disabled),'form usable after an error');
   }
   if(view==='register'){
    // Register tab: details first, then the code; details are saved with the new session's nonce.
    assert.equal(await page.$eval('[data-oac-tab=register]',el=>el.getAttribute('aria-selected')),'true','/register/ opens the New student tab');
    assert(await page.$eval('[data-oac-auth-send]',el=>el.hidden),'sign-in form hidden on /register/');
    await page.evaluate(()=>{
     window.oacAuth={authenticated:false,nonce:'guest',loginUrl:'/login/',accountUrl:'about:blank#done'};
     window.sent=[];window.rejectDetails=true;
     window.fetch=async(_,args)=>{
      if(args.body.get('action')!=='oac_account') return {ok:false,json:async()=>({})};
      const op=args.body.get('op');
      window.sent.push({op,nonce:args.headers['X-OAC-Auth-Nonce'],fields:Object.fromEntries(args.body)});
      if(op==='details'&&window.rejectDetails){window.rejectDetails=false;return {ok:false,json:async()=>({error:'Enter a valid 10-digit Indian mobile number.'})};}
      const replies={send:{message:'sent'},verify:{authenticated:true,profile_complete:false,nonce:'student'},details:{name:'Ravi Kumar',profile_complete:true}};
      return {ok:true,json:async()=>replies[op]};
     };
    });
    await page.addScriptTag({path:'../oac-theme/assets/js/customer-auth.js'});
    // Tabs switch both ways.
    await page.click('[data-oac-tab=signin]');
    assert(await page.$eval('[data-oac-auth-register]',el=>el.hidden) && !await page.$eval('[data-oac-auth-send]',el=>el.hidden));
    assert.equal(await page.$eval('#oac-auth-title',el=>el.textContent),'Sign in');
    await page.click('[data-oac-tab=register]');
    assert.equal(await page.$eval('#oac-auth-title',el=>el.textContent),'Create your account');
    const form='[data-oac-auth-register] ';
    await page.click(form+'button[type=submit]');
    assert.equal(await page.evaluate(()=>window.sent.length),0,'incomplete registration not sent');
    await page.type(form+'[name=name]','Ravi Kumar');
    await page.type(form+'[name=email]','ravi@example.test');
    await page.select(form+'[name=region]','Delhi');
    await page.type(form+'[name=phone]','98765 43210');
    await page.click(form+'[name=terms]');
    await page.click(form+'button[type=submit]');
    await page.waitForFunction(()=>!document.querySelector('[data-oac-auth-verify]').hidden && !document.querySelector('[data-oac-auth-verify] [name=code]').disabled);
    assert(await page.$eval('[data-oac-auth-tabs]',el=>el.hidden),'tabs hidden on the code step');
    assert.equal(await page.evaluate(()=>window.sent[0].fields.email),'ravi@example.test');
    await page.type('[data-oac-auth-verify] [name=code]','123456');
    await page.click('[data-oac-auth-verify] button[type=submit]');
    // The server rejects the number: the details step opens with everything already filled in.
    await page.waitForSelector('[data-oac-auth-profile]:not([hidden])');
    const first=await page.evaluate(()=>window.sent.find(s=>s.op==='details'));
    assert.equal(first.nonce,'student','registration details use the signed-in nonce');
    assert.deepEqual([first.fields.name,first.fields.country,first.fields.region,first.fields.phone,first.fields.terms,first.fields.email],['Ravi Kumar','IN','Delhi','98765 43210','1',undefined]);
    assert.equal(await page.$eval('[data-oac-auth-profile] [name=name]',el=>el.value),'Ravi Kumar','details prefilled after an error');
    assert.equal(await page.$eval('[data-oac-auth-profile] [name=region]',el=>el.value),'Delhi');
    assert(await page.$eval('[data-oac-auth-profile] [name=terms]',el=>el.checked),'terms tick kept');
    await page.click('[data-oac-auth-profile] button[type=submit]');
    await page.waitForFunction(()=>window.sent.filter(s=>s.op==='details').length===2);
    // Change email returns to the tab that asked for the code.
    await page.setContent('<!doctype html><meta charset="utf-8">'+html);
    await page.evaluate(()=>{window.oacAuth={authenticated:false,nonce:'guest',loginUrl:'/login/',accountUrl:'/my-account/'};window.fetch=async(_,a)=>({ok:true,json:async()=>(a.body.get('op')==='send'?{message:'sent'}:{})});});
    await page.addScriptTag({path:'../oac-theme/assets/js/customer-auth.js'});
    await page.type(form+'[name=name]','Ravi');await page.type(form+'[name=email]','r@example.test');await page.select(form+'[name=region]','Goa');await page.type(form+'[name=phone]','9876543210');await page.click(form+'[name=terms]');
    await page.click(form+'button[type=submit]');
    await page.waitForFunction(()=>!document.querySelector('[data-oac-auth-verify] [name=code]').disabled);
    await page.click('[data-oac-change]');
    assert(!await page.$eval('[data-oac-auth-register]',el=>el.hidden) && await page.$eval(form+'[name=name]',el=>el.value)==='Ravi','change email returns to the filled registration form');
    // Sign-in with an unknown email: no code step; a prompt switches to Register with the email filled in.
    await page.setContent('<!doctype html><meta charset="utf-8">'+html);
    await page.evaluate(()=>{window.oacAuth={authenticated:false,nonce:'guest',loginUrl:'/login/',accountUrl:'/my-account/'};window.sent=[];
     window.fetch=async(_,a)=>{if(a.body.get('action')!=='oac_account')return {ok:false,json:async()=>({})};window.sent.push(Object.fromEntries(a.body));return {ok:true,json:async()=>({message:a.body.get('intent')==='signin'?'not_found':'sent'})};};});
    await page.addScriptTag({path:'../oac-theme/assets/js/customer-auth.js'});
    await page.click('[data-oac-tab=signin]');
    await page.type('[data-oac-auth-send] [name=email]','nobody@example.test');
    await page.click('[data-oac-auth-send] button[type=submit]');
    await page.waitForSelector('[data-oac-not-found]:not([hidden])');
    assert.equal(await page.evaluate(()=>window.sent[0].intent),'signin');
    assert(await page.$eval('[data-oac-auth-verify]',el=>el.hidden) && !await page.$eval('[data-oac-auth-send]',el=>el.hidden),'stays on the email step');
    assert.match(await page.$eval('[data-oac-not-found]',el=>el.textContent),/Email not found\.\s+Please register to continue\./);
    await page.screenshot({path:'node_modules/.cache/not-found.png'});
    await page.click('[data-oac-to-register]');
    assert(!await page.$eval('[data-oac-auth-register]',el=>el.hidden),'register tab opened');
    assert.equal(await page.$eval(form+'[name=email]',el=>el.value),'nobody@example.test','email carried over');
    await page.click('[data-oac-tab=signin]');
    assert(await page.$eval('[data-oac-not-found]',el=>el.hidden),'message cleared when switching back');
   }
   for(const width of [360,1280]){
    await page.setViewport({width,height:850});
    assert(await page.evaluate(()=>[...document.querySelectorAll('main *')].every(e=>e.getBoundingClientRect().right <= innerWidth+1)),view+' overflow');
    if(['account','login'].includes(view))await page.screenshot({path:'node_modules/.cache/'+view+'-'+width+'.png',fullPage:true});
   }
  }
  console.log('PASS: seven account routes, desktop and mobile, profile update, sign-in and register tabs');
 } finally{await browser.close()}
})().catch(e=>{console.error(e);process.exitCode=1});
