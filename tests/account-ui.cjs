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
     window.fetch=async(_,args)=>({ok:true,json:async()=>({name:args.body.get('name')})});
    });
    await page.addScriptTag({path:'../oac-theme/assets/js/customer-auth.js'});
    await page.$eval('[name=name]', input => input.value='Ananya Rao');
    await page.click('[data-oac-profile] button');
    await page.waitForSelector('[data-oac-profile] [role=status]:not(:empty)');
    assert.equal(await page.$eval('[data-customer-name]',el=>el.textContent),'Ananya Rao');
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
