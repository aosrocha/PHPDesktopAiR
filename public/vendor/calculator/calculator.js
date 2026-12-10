'use strict';

function calculateExpression(input, degrees = true, x = null) {
  if (input.length > 240) throw new Error('A expressão é longa demais.');
  const source = input.toLowerCase().replace(/[×÷−π]/g, symbol =>
    ({'×':'*','÷':'/','−':'-','π':'pi'})[symbol]).replaceAll(',','.');
  const tokens = source.match(/(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?|[a-z]+|[()+*/^!%\-]|\S/g) || [];
  let index = 0;
  function take(token) {
    if (tokens[index] !== token) return false;
    index++;
    return true;
  }
  const angle = value => degrees ? value * Math.PI / 180 : value;
  const inverse = value => degrees ? value * 180 / Math.PI : value;
  const binary = new Set(['gcd','lcm','ncr','npr']);
  const functions = {
    sin: value => Math.sin(angle(value)),
    cos: value => Math.cos(angle(value)),
    tan: value => {
      const radians = angle(value);
      if (Math.abs(Math.cos(radians)) < 1e-15) throw new Error('Tangente indefinida neste ângulo.');
      return Math.tan(radians);
    },
    asin: value => inverse(Math.asin(value)), acos: value => inverse(Math.acos(value)),
    atan: value => inverse(Math.atan(value)), sinh: Math.sinh, cosh: Math.cosh, tanh: Math.tanh,
    cbrt: Math.cbrt, floor: Math.floor, ceil: Math.ceil, round: Math.round, sign: Math.sign,
    sqrt: Math.sqrt, log: Math.log10, ln: Math.log, abs: Math.abs, exp: Math.exp
  };
  function checked(value) {
    if (!Number.isFinite(value)) throw new Error('Resultado indefinido ou fora do limite.');
    return value;
  }
  function primary() {
    if (take('(')) {
      const value = sum();
      if (!take(')')) throw new Error('Feche os parênteses.');
      return value;
    }
    const token = tokens[index++];
    if (token === 'x' && x !== null) return x;
    if (token === 'pi') return Math.PI;
    if (token === 'e') return Math.E;
    if (token && /^[\d.]/.test(token)) return checked(Number(token));
    if (binary.has(token) && take('(')) {
      const a = sum();
      if (!take(';')) throw new Error('Separe os dois argumentos por ponto e vírgula.');
      const b = sum();
      if (!take(')')) throw new Error('Feche os parênteses da função.');
      return checked(calculatorIntegerFunction(token,a,b));
    }
    if (Object.hasOwn(functions, token) && take('(')) {
      const argument = sum();
      if (!take(')')) throw new Error('Feche os parênteses da função.');
      return checked(functions[token](argument));
    }
    throw new Error('Confira a expressão.');
  }
  function power() {
    let value = primary();
    while (tokens[index] === '%' || tokens[index] === '!') {
      if (take('%')) {
        value /= 100;
      } else {
        index++;
        if (!Number.isInteger(value) || value < 0 || value > 170) {
          throw new Error('O fatorial aceita números inteiros de 0 a 170.');
        }
        let result = 1;
        for (let n = 2; n <= value; n++) result *= n;
        value = result;
      }
    }
    return take('^') ? checked(value ** signed()) : value;
  }
  function signed() {
    if (take('+')) return signed();
    if (take('-')) return -signed();
    return power();
  }
  function product() {
    let value = signed();
    while (tokens[index] === '*' || tokens[index] === '/') {
      const multiply = tokens[index++] === '*';
      const other = signed();
      if (!multiply && other === 0) throw new Error('Não é possível dividir por zero.');
      value = checked(multiply ? value * other : value / other);
    }
    return value;
  }
  function sum() {
    let value = product();
    while (tokens[index] === '+' || tokens[index] === '-') {
      const add = tokens[index++] === '+';
      const other = product();
      value = checked(add ? value + other : value - other);
    }
    return value;
  }
  const result = sum();
  if (index !== tokens.length) throw new Error('Confira os operadores e os parênteses.');
  return result;
}

function openCalculator() {
  if (!appAvailable('calculator')) return;
  const key = 'app:calculator';
  const current = fileWindows.get(key);
  if (current) {
    showFileWindow(current);
    return;
  }

  const panel = document.createElement('section');
  panel.className = 'office-document native-app pf-calculator';
  panel.hidden = true;
  panel.setAttribute('role','dialog');
  panel.setAttribute('aria-label','Calculadora');
  panel.innerHTML = [
    '<header class="office-titlebar"><span class="office-brand"><span aria-hidden="true">▦</span><strong>Calculadora</strong></span>',
    '<span class="office-filename">PHPFileMan</span><button type="button" class="btn office-window-button" data-window-minimize aria-label="Minimizar">−</button>',
    '<button type="button" class="btn office-window-button office-expand" data-window-fullscreen aria-label="Tela cheia"><span></span></button>',
    '<button type="button" class="btn office-window-button office-close" data-window-close aria-label="Fechar">×</button></header>',
    '<main class="calculator-main"><form class="calculator-card">',
    '<div class="calculator-options"><strong>Calculadora científica</strong>',
    '<label data-angles>Ângulo <select name="angle"><option value="deg">Graus</option><option value="rad">Radianos</option></select></label></div>',
    '<label class="calculator-display">Expressão <input type="text" name="expression" maxlength="240" autocomplete="off" spellcheck="false" placeholder="0"></label>',
    '<output data-result aria-live="polite"></output>',
    '<div class="calculator-keys" data-scientific></div><div class="calculator-keys" data-basic></div>',
    '<button type="submit" class="btn primary calculator-equals" aria-label="Calcular">=</button></form><section class="calculator-card calculator-tools"></section></main>'
  ].join('');
  const form = panel.querySelector('form');
  const expression = form.elements.expression;
  const output = panel.querySelector('output');
  const scientific = panel.querySelector('[data-scientific]');
  let resultShown = false;

  function clearResult() {
    output.textContent = '';
    output.classList.remove('error');
  }
  function put(value) {
    const operator = /^[+×÷^!%−-]$/.test(value);
    if (resultShown && !operator) expression.value = '';
    const start = expression.selectionStart;
    const end = expression.selectionEnd;
    if (expression.value.length - (end-start) + value.length <= expression.maxLength) {
      expression.setRangeText(value,start,end,'end');
    }
    resultShown = false;
    clearResult();
    expression.focus({preventScroll:true});
  }
  function erase() {
    const start = expression.selectionStart;
    const end = expression.selectionEnd;
    expression.setRangeText('',start===end ? Math.max(start-1,0) : start,end,'end');
    expression.focus({preventScroll:true});
    resultShown = false;
    clearResult();
  }
  function clear() {
    expression.value = '';
    resultShown = false;
    clearResult();
    expression.focus({preventScroll:true});
  }
  function makeKeys(host, keys) {
    for (const [label,value,description] of keys) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'btn';
      button.textContent = label;
      if (description) button.setAttribute('aria-label',description);
      button.onclick = value === 'clear' ? clear : value === 'erase' ? erase : () => put(value);
      host.append(button);
    }
  }
  makeKeys(panel.querySelector('[data-basic]'),[
    ['C','clear','Limpar'],['⌫','erase','Apagar último caractere'],['%','%','Porcentagem, dividir por cem'],['÷','÷','Dividir'],
    ['7','7'],['8','8'],['9','9'],['×','×','Multiplicar'],
    ['4','4'],['5','5'],['6','6'],['−','−','Subtrair'],
    ['1','1'],['2','2'],['3','3'],['+','+','Somar'],
    ['(','('],['0','0'],[',',',','Vírgula decimal'],[')',')']
  ]);
  makeKeys(scientific,[
    ['sen','sin(','Seno'],['cos','cos(','Cosseno'],['tan','tan(','Tangente'],['√','sqrt(','Raiz quadrada'],
    ['log','log(','Logaritmo base 10'],['ln','ln(','Logaritmo natural'],['xʸ','^','Potência'],['n!','!','Fatorial'],
    ['π','π','Pi'],['e','e','Número de Euler'],['|x|','abs(','Valor absoluto'],['eˣ','exp(','Exponencial']
  ]);
  expression.oninput = () => {
    resultShown = false;
    clearResult();
  };
  form.onsubmit = event => {
    event.preventDefault();
    const input = expression.value.trim();
    if (!input || resultShown) return;
    try {
      const value = calculateExpression(input,form.elements.angle.value === 'deg');
      const display = String(Number(value.toPrecision(15))).replace('.',',');
      clearResult();
      output.textContent = input + ' = ' + display;
      expression.value = display;
      resultShown = true;
    } catch (error) {
      output.classList.add('error');
      output.textContent = error.message;
    }
    expression.focus({preventScroll:true});
  };
  expression.addEventListener('keydown',event => {
    if (event.key === 'Escape') {
      event.preventDefault();
      clear();
    } else if (event.key === '=') {
      event.preventDefault();
      form.requestSubmit();
    }
  });
  setupCalculatorTools(panel.querySelector('.calculator-tools'), () => form.elements.angle.value === 'deg', () => expression.value);
  const state = registerFileWindow(key,{name:'Calculadora'},panel);
  state.onShow = () => expression.focus({preventScroll:true});
  if (activeFileWindow === state) state.onShow();
}

document.querySelector('[data-open-calculator]').onclick = () => {
  try { openCalculator(); } catch (error) { toast(error.message,true); }
};
