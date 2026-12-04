// Browser e2e: photo rejection in the review queue, owner reply to a review, hours exceptions.
// Run via scripts/e2e/run.sh (needs MySQL on DB_PORT and node with puppeteer-core).
const puppeteer = require('puppeteer-core');
const B = process.env.BASE_URL || 'http://127.0.0.1:8899', O = '/downloads/e2e/';
const sleep = (ms) => new Promise(r => setTimeout(r, ms));
(async () => {
  const b = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: 'new', args: ['--no-sandbox','--disable-dev-shm-usage','--lang=ar-EG'] });
  const p = await b.newPage(); await p.setViewport({width:1280,height:900,deviceScaleFactor:1});
  const login = async (user) => { await p.evaluate(async(u)=>{const r=await fetch('/api/auth/login',{method:'POST',headers:{'Content-Type':'application/json',Accept:'application/json'},body:JSON.stringify({login:u,password:'demo-password-123'})});const d=await r.json();sessionStorage.setItem('dalil_token',d.token);}, user); };

  // 1. Photo rejection in the queue
  await p.goto(B+'/owner',{waitUntil:'domcontentloaded'}); await sleep(300);
  await login('user@dalil.test');
  await p.goto(B+'/places/1',{waitUntil:'domcontentloaded'}); await sleep(1200);
  const el = await p.$('#ph-file');
  console.log('photo form visible:', await p.evaluate(()=>!document.getElementById('photo-form').classList.contains('hidden')));
  await el.uploadFile('/tmp/photo-upload.jpg');
  await p.evaluate(()=>{document.getElementById('ph-consent').checked=true;document.getElementById('ph-send').click();});
  await sleep(2000);
  console.log('photo msg:', await p.evaluate(()=>document.getElementById('photo-msg').textContent));
  await login('reviewer@dalil.test');
  await p.goto(B+'/admin/queue',{waitUntil:'domcontentloaded'}); await sleep(400);
  await p.evaluate(()=>{document.getElementById('login').value='reviewer@dalil.test';document.getElementById('password').value='demo-password-123';document.getElementById('do-login').click();}); await sleep(2000);
  console.log('login check:', await p.evaluate(async()=>{const t=sessionStorage.getItem('dalil_token');const r=await fetch('/api/admin/queue',{headers:{Authorization:'Bearer '+t,Accept:'application/json'}});return r.status+' '+t.slice(0,6);}));
  const before = await p.evaluate(()=>document.querySelectorAll('#items [data-id]').length);
  console.log('queue items:', before, 'types:', await p.evaluate(()=>Array.from(document.querySelectorAll('#items [data-type]')).map(x=>x.dataset.type).join(',')));
  console.log('gate text:', await p.evaluate(()=>document.body.innerText.slice(0,300)));
  await p.evaluate(()=>{const item=document.querySelector('#items [data-type="photo"]');item.querySelector('.why').value='الصورة غير واضحة';item.querySelector('[data-d="reject"]').click();});
  await sleep(1500);
  const after = await p.evaluate(()=>document.querySelectorAll('#items [data-id]').length);
  console.log('photo reject: items before/after =', before, after);
  await p.screenshot({path:O+'queue-after-reject.png',captureBeyondViewport:false});

  // 2. Owner reply to a review
  await login('owner@dalil.test');
  await p.goto(B+'/owner/reviews/1',{waitUntil:'domcontentloaded'}); await sleep(1200);
  await p.evaluate(()=>{const box=document.querySelector('#list .review, #list [data-id]');box.querySelector('textarea').value='شكرًا لتقييمك، في انتظارك دائمًا.';box.querySelector('.save').click();});
  await sleep(1200);
  const replied = await p.evaluate(()=>document.body.innerText.includes('شكرًا لتقييمك'));
  console.log('owner reply shown:', replied);
  await p.screenshot({path:O+'owner-reply.png',captureBeyondViewport:false});

  // 3. Hours exceptions
  await p.goto(B+'/owner/hours/1',{waitUntil:'domcontentloaded'}); await sleep(1200);
  await p.evaluate(()=>{document.getElementById('add-exc').click();});
  await sleep(400);
  await p.evaluate(()=>{const row=document.querySelector('#exc .excrow');row.querySelector('.d').value='25/12/2026';row.querySelector('.cl').checked=true;});
  await p.click('#save'); await sleep(1200);
  const msg = await p.evaluate(()=>document.getElementById('msg').textContent);
  console.log('hours save msg:', msg);
  await p.screenshot({path:O+'hours-exception.png',captureBeyondViewport:false});
  await b.close();
  if (!(before > after) || !replied || !msg.includes('تم الحفظ')) { console.error('E2E FAILED'); process.exit(1); }
  console.log('E2E OK');
})().catch(e=>{console.error('FATAL',e.message);process.exit(1);});
