'use strict';

function calculatorIntegerFunction(name, a, b, steps = []) {
  if (![a,b].every(n => Number.isSafeInteger(n) && n >= 0)) throw new Error('Use dois inteiros não negativos.');
  if (name === 'gcd' || name === 'lcm') {
    let x = a, y = b;
    while (y) {
      steps.push(x+' = '+Math.floor(x/y)+' × '+y+' + '+x%y);
      [x,y] = [y,x%y];
    }
    steps.push('O último divisor antes do resto zero dá MDC = '+x+'.');
    if (name==='lcm') steps.push(x?'MMC = ('+a+' ÷ '+x+') × '+b+'.':'MMC = 0, pois os dois valores são zero.');
    return name === 'gcd' ? x : x ? a/x*b : 0;
  }
  if (b > a || a > 170) throw new Error('Use 0 ≤ r ≤ n ≤ 170.');
  const count = name === 'ncr' ? Math.min(b,a-b) : b;
  steps.push(name === 'ncr' ? 'Combine sem ordem pela fórmula n! ÷ (r! × (n−r)!).' : 'Conte arranjos ordenados pela fórmula n! ÷ (n−r)!.');
  steps.push(name==='ncr' ? a+'! ÷ ('+b+'! × '+(a-b)+'!)' : a+'! ÷ '+(a-b)+'!');
  let result = 1;
  for (let i=1; i<=count; i++) result *= (a-i+1)/(name === 'ncr' ? i : 1);
  return result <= Number.MAX_SAFE_INTEGER ? Math.round(result) : result;
}

function calculatorDates(start, end, offset) {
  const day = 86400000;
  const read = text => {
    const time = Date.parse(text+'T00:00:00Z');
    if (!/^\d{4}-\d{2}-\d{2}$/.test(text) || !Number.isFinite(time) ||
        new Date(time).toISOString().slice(0,10) !== text) throw new Error('Informe uma data válida.');
    return time;
  };
  const first = read(start);
  if (end) {
    const difference = (read(end)-first)/day;
    const count = Math.abs(difference);
    return difference+' dias corridos\n'+Math.floor(count/7)+' semanas e '+count%7+' dias'+(difference<0?' em ordem inversa':'');
  }
  if (!Number.isSafeInteger(offset) || Math.abs(offset)>3652424) throw new Error('Informe uma quantidade inteira de dias.');
  const date = new Date(first+offset*day);
  if (date.getUTCFullYear()<1 || date.getUTCFullYear()>9999) throw new Error('Data fora do intervalo de 0001 a 9999.');
  return date.toLocaleDateString('pt-BR',{weekday:'long',year:'numeric',month:'2-digit',day:'2-digit',timeZone:'UTC'});
}

function calculatorBits(first, second, radix, width, operation) {
  const limit = (1n << BigInt(width))-1n;
  const read = input => {
    const patterns = {2:/^[01]+$/,8:/^[0-7]+$/,10:/^[0-9]+$/,16:/^[\da-f]+$/i};
    const prefix = {2:'0b',8:'0o',10:'',16:'0x'};
    const text = input.trim();
    if (!patterns[radix].test(text) || text.length>64) throw new Error('Use apenas dígitos válidos para a base escolhida.');
    const number = BigInt(prefix[radix]+text);
    if (number>limit) throw new Error('O valor excede '+width+' bits.');
    return number;
  };
  const a=read(first);
  if (operation==='convert') return a;
  if (operation==='not') return a^limit;
  if (operation==='left' || operation==='right') {
    const shift=calculatorNumber(second);
    if (!Number.isInteger(shift) || shift<0 || shift>=width) throw new Error('Informe um deslocamento decimal entre 0 e '+(width-1)+'.');
    return operation==='left' ? (a<<BigInt(shift))&limit : a>>BigInt(shift);
  }
  const b=read(second);
  return operation==='and' ? a&b : operation==='or' ? a|b : a^b;
}

function calculatorPlot(canvas, values, minimum, maximum, label, bars = false) {
  const sorted=values.filter(Number.isFinite).sort((a,b)=>a-b);
  if (!sorted.length) throw new Error('Nenhum ponto definido nesse intervalo. Confira a expressão e o domínio.');
  const low=bars ? 0 : sorted[Math.floor((sorted.length-1)*.02)];
  const high=sorted[Math.ceil((sorted.length-1)*(bars ? 1 : .98))];
  const margin=high===low ? (Math.abs(high)*.08 || 1) : Math.max((high-low)*.08, Number.MIN_VALUE);
  const bottom=bars ? 0 : low-margin, top=high+margin;
  if (!Number.isFinite(top-bottom) || top===bottom) throw new Error('Intervalo vertical fora do limite.');
  const ctx=canvas.getContext('2d');
  const w=canvas.width, h=canvas.height, left=85, right=w-26, topEdge=18, bottomEdge=h-40;
  const x=i=>left+(right-left)*i/Math.max(1,values.length-1);
  const y=n=>bottomEdge-(bottomEdge-topEdge)*((n-bottom)/(top-bottom));
  ctx.fillStyle='#f8fafc'; ctx.fillRect(0,0,w,h);
  ctx.font='18px system-ui'; ctx.lineWidth=1;
  for (let i=0;i<=4;i++) {
    const xx=left+(right-left)*i/4, yy=topEdge+(bottomEdge-topEdge)*i/4;
    ctx.strokeStyle='#d5dfeb'; ctx.beginPath();
    ctx.moveTo(left,yy); ctx.lineTo(right,yy); ctx.moveTo(xx,topEdge); ctx.lineTo(xx,bottomEdge); ctx.stroke();
    ctx.fillStyle='#31445c';
    ctx.textAlign='right'; ctx.fillText(Number((top+(bottom-top)*i/4).toPrecision(3)), left-6, yy+6, left-9);
    ctx.textAlign='center'; ctx.fillText(Number((minimum+(maximum-minimum)*i/4).toPrecision(3)), xx,bottomEdge+24,70);
  }
  ctx.save(); ctx.beginPath(); ctx.rect(left,topEdge,right-left,bottomEdge-topEdge); ctx.clip();
  ctx.strokeStyle='#879bb5'; ctx.beginPath();
  if (minimum<=0 && maximum>=0) { const zero=left+(right-left)*(-minimum)/(maximum-minimum); ctx.moveTo(zero,topEdge); ctx.lineTo(zero,bottomEdge); }
  if (bottom<=0 && top>=0) { ctx.moveTo(left,y(0)); ctx.lineTo(right,y(0)); }
  ctx.stroke();
  ctx.strokeStyle=ctx.fillStyle='#2364cd'; ctx.lineWidth=3; ctx.beginPath();
  let previous=null;
  values.forEach((value,i)=>{
    const yy=y(value);
    if (!Number.isFinite(value) || !Number.isFinite(yy) || Math.abs(yy)>h*4) { previous=null; return; }
    if (bars) {
      const width=(right-left)/values.length;
      ctx.fillRect(left+i*width+1,yy,Math.max(1,width-2),bottomEdge-yy);
    } else if (previous!==null && Math.abs(previous-yy)<h*.8) ctx.lineTo(x(i),yy);
    else ctx.moveTo(x(i),yy);
    previous=yy;
  });
  ctx.stroke(); ctx.restore();
  canvas.setAttribute('aria-label',label);
  canvas.hidden=false;
}
