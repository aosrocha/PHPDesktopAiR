'use strict';

const calculatorUnits = {
  volume: {'L':1,'mL':.001,'m³':1000,'gal EUA':3.785411784},
  length: {'m':1,'mm':.001,'cm':.01,'km':1000,'pol':.0254,'pé':.3048,'mi':1609.344},
  mass: {'kg':1,'mg':.000001,'g':.001,'t':1000,'lb':.45359237,'oz':.028349523125},
  weight: {'N':1,'kN':1000,'kgf':9.80665,'lbf':4.4482216152605},
  temperature: {'°C':1,'°F':1,'K':1},
  energy: {'J':1,'kJ':1000,'cal':4.184,'kcal':4184,'Wh':3600,'kWh':3600000,'eV':1.602176634e-19}
};

function calculatorNumber(value) {
  const text = value.trim().replace(',','.');
  if (!/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?$/i.test(text) || !Number.isFinite(Number(text))) {
    throw new Error('Informe números válidos.');
  }
  return Number(text);
}

function calculatorFormat(value) {
  if (!Number.isFinite(value)) throw new Error('Resultado fora do limite.');
  return String(Number(value.toPrecision(12))).replace('.',',');
}

function convertCalculatorUnit(kind, value, from, to) {
  if (kind !== 'temperature') return value*calculatorUnits[kind][from]/calculatorUnits[kind][to];
  let celsius = from === '°F' ? (value-32)*5/9 : from === 'K' ? value-273.15 : value;
  if (celsius < -273.1500000001) throw new Error('A temperatura está abaixo do zero absoluto.');
  celsius = Math.max(celsius,-273.15);
  return to === '°F' ? celsius*9/5+32 : to === 'K' ? celsius+273.15 : celsius;
}

function calculateElectrical(target, first, second) {
  if (first < 0 || second < 0) throw new Error('Informe valores não negativos para o circuito resistivo.');
  if ((['R','I'].includes(target) && second === 0)) throw new Error('O divisor deve ser maior que zero.');
  return ['R','I'].includes(target) ? first/second : first*second;
}

function solveCalculatorQuadratic(a,b,c) {
  if (a === 0) throw new Error('O coeficiente a deve ser diferente de zero.');
  const delta = b*b-4*a*c;
  if (!Number.isFinite(delta)) throw new Error('Coeficientes fora do limite.');
  if (delta < 0) return {delta, real:-b/(2*a), imaginary:Math.sqrt(-delta)/(2*Math.abs(a))};
  if (delta === 0) return {delta, roots:[-b/(2*a)]};
  const q = -.5*(b+(b < 0 ? -1 : 1)*Math.sqrt(delta));
  return {delta, roots:[q/a,c/q].sort((x,y)=>x-y)};
}

function calculatorStatistics(values) {
  const sorted = [...values].sort((a,b)=>a-b);
  const count = sorted.length;
  const middle = Math.floor(count/2);
  const total = sorted.reduce((sum,n)=>sum+n,0);
  const mean = total/count;
  const squares = sorted.reduce((sum,n)=>sum+(n-mean)**2,0);
  return {count, total, mean, median:count%2 ? sorted[middle] : (sorted[middle-1]+sorted[middle])/2,
    min:sorted[0], max:sorted.at(-1), population:Math.sqrt(squares/count),
    sample:count > 1 ? Math.sqrt(squares/(count-1)) : null};
}

function setupCalculatorTools(host, degrees, expression, showSteps) {
  host.innerHTML = '<h2>Ferramentas</h2><label>Ferramenta <select data-tool>' +
    '<option value="currency">Conversor de moedas</option><option value="units">Conversor de unidades</option>' +
    '<option value="electrical">Elétrica</option><option value="linear">Equação de 1º grau</option><option value="quadratic">Equação de 2º grau</option><option value="cubic">Equação de 3º grau</option><option value="biquadratic">Equação biquadrada</option><option value="factor">Fatoração em números primos</option>' +
    '<option value="stats">Estatística e histograma</option><option value="graph">Gráfico de função</option><option value="dates">Cálculo de datas</option><option value="bits">Programador</option></select></label><form data-tool-form></form>';
  const selector = host.querySelector('[data-tool]');
  const form = host.querySelector('form');
  const currencies = ['BRL','USD','EUR','GBP','JPY','CAD','AUD','CHF','ARS','CLP','MXN'];
  const unitNames = {volume:'Volume',length:'Comprimento',mass:'Massa',weight:'Peso (força)',temperature:'Temperatura',energy:'Energia'};
  const electrical = {R:['Resistência (Ω)','Tensão (V)','Corrente (A)','Ω'],V:['Tensão (V)','Resistência (Ω)','Corrente (A)','V'],
    I:['Corrente (A)','Tensão (V)','Resistência (Ω)','A'],P:['Potência (W)','Tensão (V)','Corrente (A)','W']};
  const field = (name,label) => '<label>'+label+' <input required name="'+name+'" maxlength="40" inputmode="decimal"></label>';
  const select = (name,label) => '<label>'+label+' <select name="'+name+'"></select></label>';
  function choices(name, entries) {
    form.elements[name].replaceChildren(...entries.map(entry=>new Option(entry[1],entry[0])));
  }
  const sameLabels = items => items.map(item=>[item,item]);
  function render() {
    const kind = selector.value;
    const layouts = {
      currency:field('value','Valor')+select('from','De')+select('to','Para'),
      units:select('category','Grandeza')+field('value','Valor')+select('from','De')+select('to','Para'),
      electrical:select('target','Calcular')+field('first','Primeiro valor')+field('second','Segundo valor'),
      factor:field('value','Inteiro positivo'),
      linear:'<p>ax + b = 0</p>'+field('a','a')+field('b','b'),
      cubic:'<p>ax³ + bx² + cx + d = 0</p>'+field('a','a')+field('b','b')+field('c','c')+field('d','d'),
      biquadratic:'<p>ax⁴ + bx² + c = 0</p>'+field('a','a')+field('b','b')+field('c','c'),
      quadratic:'<p>ax² + bx + c = 0</p>'+field('a','a')+field('b','b')+field('c','c'),
      graph:'<label class="calculator-wide">f(x) <input required name="fn" maxlength="240" placeholder="x^2-4"></label>'+
        field('min','X mínimo')+field('max','X máximo')+
        '<p class="small muted">Use x e multiplicação explícita, como 2*x. Funções extras: asin, acos, atan, sinh, cosh, tanh, cbrt, floor, ceil, round, sign, gcd, lcm, ncr e npr. Separe argumentos por ponto e vírgula.</p>',
      dates:select('operation','Operação')+'<label>Data inicial <input type="date" required name="start"></label>'+
        '<label>Data final <input type="date" name="end" required></label>'+field('offset','Dias a somar ou subtrair'),
      bits:select('operation','Operação')+select('radix','Base de entrada')+select('width','Largura')+
        '<label>A <input required name="first" maxlength="64" spellcheck="false"></label>'+
        '<label>B <input required name="second" maxlength="64" spellcheck="false"></label>',
      stats:'<label>Valores <textarea required name="values" rows="4" maxlength="10000" placeholder="1; 2; 3,5"></textarea></label>'+
        '<p class="small muted">Separe os valores por ponto e vírgula, espaço ou quebra de linha. Use vírgula para decimais.</p>'
    };
    form.innerHTML = layouts[kind]+'<button class="btn primary" type="submit">'+
      (kind==='currency'?'Consultar e converter':kind==='units'?'Converter':'Calcular')+
      '</button><output data-tool-result aria-live="polite"></output><canvas role="img" width="680" height="370" hidden></canvas>';
    const toggle = (name,visible) => {
      const input=form.elements[name];
      input.disabled=!visible;
      input.labels[0].hidden=!visible;
    };
    if (kind==='graph') {
      if (expression().includes('x')) form.elements.fn.value=expression();
      form.elements.min.value='-10';
      form.elements.max.value='10';
    } else if (kind==='dates') {
      choices('operation',[['difference','Diferença entre datas'],['add','Somar ou subtrair dias']]);
      const update=()=>{
        const difference=form.elements.operation.value==='difference';
        toggle('end',difference); toggle('offset',!difference);
      };
      form.elements.operation.onchange=update; update();
    } else if (kind==='bits') {
      choices('radix',[[10,'Decimal'],[2,'Binário'],[8,'Octal'],[16,'Hexadecimal']]);
      choices('width',[8,16,32,64].map(n=>[n,n+' bits']));
      form.elements.width.value='32';
      choices('operation',[['convert','Converter bases'],['not','NOT'],['and','AND'],['or','OR'],['xor','XOR'],['left','Deslocar à esquerda'],['right','Deslocar à direita']]);
      const update=()=>{
        const operation=form.elements.operation.value;
        toggle('second',!['convert','not'].includes(operation));
        form.elements.second.labels[0].firstChild.textContent=['left','right'].includes(operation)?'Bits a deslocar (decimal) ':'B ';
      };
      form.elements.operation.onchange=update; update();
    } else if (kind==='currency') {
      choices('from',sameLabels(currencies)); choices('to',sameLabels(currencies));
      form.elements.from.value='USD';
    } else if (kind==='units') {
      choices('category',Object.entries(unitNames));
      const update = () => {
        const units=Object.keys(calculatorUnits[form.elements.category.value]);
        choices('from',sameLabels(units)); choices('to',sameLabels(units));
        form.elements.to.selectedIndex=1;
      };
      form.elements.category.onchange=update;
      update();
    } else if (kind==='electrical') {
      choices('target',Object.entries(electrical).map(([key,labels])=>[key,labels[0]]));
      const update = () => {
        const labels=electrical[form.elements.target.value];
        form.elements.first.labels[0].firstChild.textContent=labels[1]+' ';
        form.elements.second.labels[0].firstChild.textContent=labels[2]+' ';
      };
      form.elements.target.onchange=update;
      update();
    }
  }
  selector.onchange=()=>{ render(); showSteps([]); };
  form.onsubmit=async event => {
    event.preventDefault();
    const kind=selector.value;
    showSteps([]);
    const result=form.querySelector('output');
    const submit=form.querySelector('button');
    const value=name=>form.elements[name].value;
    const number=name=>calculatorNumber(value(name));
    const format=calculatorFormat;
    result.classList.remove('error');
    result.textContent='';
    const canvas=form.querySelector('canvas');
    canvas.hidden=true;
    const plot=(fn,min,max,label)=>{
      if (max<=min || !Number.isFinite(max-min)) throw new Error('X máximo deve ser maior que X mínimo.');
      const points=Array.from({length:401},(_,i)=>fn(min+(max-min)*i/400));
      calculatorPlot(canvas,points,min,max,label);
    };
    try {
      if (kind==='currency') {
        const amount=number('value'), from=value('from'), to=value('to');
        submit.disabled=true;
        result.textContent='Consultando a AwesomeAPI…';
        const {rate,timestamp}=await fetchJson('?action=calculatorQuote&'+new URLSearchParams({from,to}));
        if (!timestamp) {
          result.textContent=format(amount)+' '+to;
          return;
        }
        const date=new Date(timestamp*1000).toLocaleString('pt-BR');
        result.textContent=format(amount*rate)+' '+to+'\n1 '+from+' = '+format(rate)+' '+to+'\nAwesomeAPI · '+date;
      } else if (kind==='units') {
        result.textContent=format(convertCalculatorUnit(value('category'),number('value'),value('from'),value('to')))+' '+value('to');
      } else if (kind==='electrical') {
        const target=value('target');
        result.textContent=format(calculateElectrical(target,number('first'),number('second')))+' '+electrical[target][3];
      } else if (kind==='graph') {
        const fn=value('fn');
        plot(x=>{
          try { return calculateExpression(fn,degrees(),x); } catch { return NaN; }
        },number('min'),number('max'),'Gráfico de f(x) = '+fn);
        result.textContent='f(x) = '+fn+' · '+(degrees()?'Graus':'Radianos');
      } else if (kind==='dates') {
        result.textContent=value('operation')==='difference'
          ? calculatorDates(value('start'),value('end'))
          : calculatorDates(value('start'),'',number('offset'));
      } else if (kind==='bits') {
        const bits=calculatorBits(value('first'),value('second'),Number(value('radix')),Number(value('width')),value('operation'));
        result.textContent='BIN '+bits.toString(2).padStart(Number(value('width')),'0')+
          '\nOCT '+bits.toString(8)+'\nDEC '+bits.toString(10)+'\nHEX '+bits.toString(16).toUpperCase();
      } else if (kind==='factor') {
        const steps=[];
        const integer=number('value');
        result.textContent=integer+' = '+calculatorPrimeFactors(integer,steps);
        showSteps([...steps,result.textContent]);
      } else if (['linear','quadratic','cubic','biquadratic'].includes(kind)) {
        const coefficients=['a','b','c','d'].filter(key=>form.elements[key]).map(number);
        const solution=calculatorPolynomial(kind,coefficients);
        result.textContent=solution.result;
        showSteps(solution.steps);
        if (Number.isFinite(solution.max-solution.min) && solution.max>solution.min) {
          plot(solution.evaluate,solution.min,solution.max,'Gráfico da equação');
        }
      } else {
        const values=value('values').trim().split(/[;\s]+/).map(calculatorNumber);
        const stats=calculatorStatistics(values);
        result.textContent='N = '+stats.count+' · Soma = '+format(stats.total)+'\nMédia = '+format(stats.mean)+'\nMediana = '+format(stats.median)+
          '\nMínimo = '+format(stats.min)+' · Máximo = '+format(stats.max)+'\nDesvio padrão populacional = '+format(stats.population)+
          (stats.sample===null?'':'\nDesvio padrão amostral = '+format(stats.sample));
        if (stats.max>stats.min && Number.isFinite(stats.max-stats.min)) {
          const count=Math.min(20,Math.ceil(Math.sqrt(values.length)));
          const bins=Array(count).fill(0);
          for (const n of values) bins[Math.min(count-1,Math.floor((n-stats.min)/(stats.max-stats.min)*count))]++;
          calculatorPlot(canvas,bins,stats.min,stats.max,'Histograma de frequências',true);
        }
      }
    } catch (error) {
      result.classList.add('error');
      result.textContent=error.message;
    } finally {
      submit.disabled=false;
    }
  };
  form.oninput=()=>{ form.querySelector('output').textContent=''; form.querySelector('canvas').hidden=true; };
  render();
  return kind=>{
    selector.value=kind;
    selector.onchange();
    const input=form.elements.value;
    if (input && /^\d+$/.test(expression().trim())) input.value=expression().trim();
    input?.focus();
  };
}
