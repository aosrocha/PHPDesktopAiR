'use strict';

function calculatorSteps(host, steps) {
  const list=host.querySelector('ol');
  list.replaceChildren(...steps.map(step=>{
    const item=document.createElement('li');
    item.textContent=step;
    return item;
  }));
  host.querySelector('p').hidden=steps.length>0;
}

function calculatorPrimeFactors(n, steps) {
  if (!Number.isInteger(n) || n<2 || n>1e12) throw new Error('Use um inteiro de 2 a 1 trilhão.');
  const factors=[];
  for (let divisor=2; divisor<=n/divisor; divisor=divisor===2?3:divisor+2) {
    while (n%divisor===0) {
      steps.push(n+' ÷ '+divisor+' = '+n/divisor);
      n/=divisor;
      factors.push(divisor);
    }
  }
  if (n>1) {
    steps.push(n+' é primo e entra na fatoração.');
    factors.push(n);
  }
  return factors.join(' × ');
}

function calculatorPolynomial(kind, coefficients) {
  const [a,b,c,d]=coefficients;
  const f=calculatorFormat;
  if (a===0) throw new Error('O coeficiente a deve ser diferente de zero.');
  const steps=[], roots=[];
  let center=0, radius=5, result;
  const unique=()=>roots.sort((x,y)=>x-y).filter((root,i)=>!i || Math.abs(root-roots[i-1])>1e-12*Math.max(1,Math.abs(root)));
  let evaluate;
  if (kind==='linear') {
    steps.push('Isole o termo em x. ax = −b.','Divida ambos os lados por a. x = ('+f(-b)+') ÷ '+f(a)+'.');
    roots.push(-b/a);
    evaluate=x=>a*x+b;
  } else if (kind==='quadratic' || kind==='biquadratic') {
    const fourth=kind==='biquadratic';
    if (fourth) steps.push('Substitua t = x². A equação passa a ser at² + bt + c = 0.');
    const solution=solveCalculatorQuadratic(a,b,c);
    steps.push('Calcule o discriminante. Δ = ('+f(b)+')² − 4 × '+f(a)+' × '+f(c)+' = '+f(solution.delta)+'.');
    if (solution.roots) {
      steps.push('Aplique a fórmula ('+f(-b)+' ± √'+f(solution.delta)+') ÷ ('+f(2*a)+').');
      if (fourth) {
        for (const t of solution.roots) {
          if (t<0) steps.push('t = '+f(t)+' é negativo e não origina raízes reais de x.');
          else {
            steps.push('t = '+f(t)+' implica x = ±√'+f(t)+'.');
            roots.push(-Math.sqrt(t),Math.sqrt(t));
          }
        }
      } else roots.push(...solution.roots);
    } else {
      steps.push('Como Δ é negativo, a equação auxiliar não tem raízes reais.');
      if (!fourth) result='x = '+f(solution.real)+' ± '+f(solution.imaginary)+'i';
    }
    center=fourth?0:-b/(2*a);
    if (fourth && -b/(2*a)>0) radius=Math.max(radius,Math.sqrt(-b/(2*a))*1.5);
    evaluate=fourth ? x=>(a*x*x+b)*x*x+c : x=>(a*x+b)*x+c;
  } else {
    evaluate=x=>((a*x+b)*x+c)*x+d;
    const B=b/a,C=c/a,D=d/a;
    const limit=1+Math.max(Math.abs(B),Math.abs(C),Math.abs(D));
    if (!Number.isFinite(limit) || limit>1e15) throw new Error('A proporção dos coeficientes excede o limite numérico.');
    steps.push('Divida por a para obter x³ + ('+f(B)+')x² + ('+f(C)+')x + ('+f(D)+') = 0.');
    const turns=solveCalculatorQuadratic(3,2*B,C).roots || [];
    const points=[-limit,...turns.filter(x=>Math.abs(x)<limit),limit];
    const normal=x=>((x+B)*x+C)*x+D;
    const nearZero=(x,y)=>Math.abs(y)<=Number.EPSILON*16*(Math.abs(x)**3+Math.abs(B*x*x)+Math.abs(C*x)+Math.abs(D));
    steps.push(turns.length?'Use os zeros da derivada para separar os intervalos monotônicos. Pontos críticos: '+turns.map(f).join(', ')+'.':
      'A derivada não tem zeros reais. A função é monotônica.');
    for (const point of points) {
      if (nearZero(point,normal(point))) {
        roots.push(point);
        steps.push('f('+f(point)+') ≈ 0. Esse ponto é uma raiz.');
      }
    }
    for (let i=1;i<points.length;i++) {
      let left=points[i-1], right=points[i], yl=normal(left);
      const yr=normal(right);
      if (nearZero(left,yl) || nearZero(right,yr) || Math.sign(yl)===Math.sign(yr)) continue;
      const start=left, end=right;
      for (let j=0;j<180;j++) {
        const mid=left+(right-left)/2, y=normal(mid);
        if (y===0 || mid===left || mid===right) { left=right=mid; break; }
        if (Math.sign(y)===Math.sign(yl)) { left=mid; yl=y; }
        else right=mid;
      }
      const root=left+(right-left)/2;
      roots.push(root);
      steps.push('Há troca de sinal entre '+f(start)+' e '+f(end)+'. A bisseção aproxima a raiz em '+f(root)+'.');
    }
  }
  const real=unique();
  result ??= real.length ? real.map((root,i)=>'x'+(i+1)+' = '+f(root)).join('\n') : 'Sem raízes reais.';
  radius=Math.max(radius,...real.map(root=>Math.abs(root-center)*1.3));
  steps.push('Resultado: '+result.replaceAll('\n',' · '));
  return {steps,result,evaluate,min:center-radius,max:center+radius};
}
