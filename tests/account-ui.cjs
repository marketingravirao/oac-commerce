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
  for(const view of ['login','account','courses','orders','profile','cart']){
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
    await page.type('[data-oac-auth-profile] [name=phone]','12345');
    await page.click('[data-oac-auth-profile] [name=terms]');
    await page.click('[data-oac-auth-profile] button[type=submit]');
    await page.waitForSelector('.oac-auth-modal__status.is-error');
    const last=await page.evaluate(()=>window.sent.at(-1));
    assert.equal(last.op,'details');
    assert.equal(last.nonce,'student','details step uses the signed-in nonce');
    assert(!await page.$eval('[data-oac-auth-profile] button[type=submit]',el=>el.disabled),'form usable after an error');
   }
   for(const width of [360,1280]){
    await page.setViewport({width,height:850});
    assert(await page.evaluate(()=>[...document.querySelectorAll('main *')].every(e=>e.getBoundingClientRect().right <= innerWidth+1)),view+' overflow');
    if(['account','login'].includes(view))await page.screenshot({path:'node_modules/.cache/'+view+'-'+width+'.png',fullPage:true});
   }
  }
  console.log('PASS: six account routes, desktop and mobile, profile update');
 } finally{await browser.close()}
})().catch(e=>{console.error(e);process.exitCode=1});
