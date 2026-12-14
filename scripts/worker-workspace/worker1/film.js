const fs=require('fs'),z=require('zlib'),{sin,cos,PI,min,max,round,floor}=Math
const S=4,W=960*S,H=540*S,pix=new Uint32Array(W*H)
let M=[1,0,0,0,1,0],stack=[]
function enter(x,y,s=1,a=0,h=Math.abs(s)){stack.push(M);let [A,B,C,D,E,F]=M,u=cos(a),v=sin(a);M=[(A*u+B*v)*s,(B*u-A*v)*h,C+A*x+B*y,(D*u+E*v)*s,(E*u-D*v)*h,F+D*x+E*y]}
function out(){M=stack.pop()}
let rows=Array.from({length:H},()=>[])
function poly(c,p){let [a,b,d,e,f,g]=M,l=H,r=0,X,Y
for(let i=-2;i<p.length;i+=2){let j=i<0?p.length-2:i,x=S*(a*p[j]+b*p[j+1]+d),y=S*(e*p[j]+f*p[j+1]+g)
if(i>=0){let m=max(0,round(min(y,Y))),n=min(H,round(max(y,Y))),k=(x-X)/(y-Y);l=min(l,m);r=max(r,n);for(let t=m;t<n;t++)rows[t].push(round(X+(t+.5-Y)*k))}
X=x;Y=y}
let color=parseInt(c,16)
for(let t=l;t<r;t++){let a=rows[t];if(a.length==2&&a[0]>a[1])a.reverse();if(a.length>2)a.sort((x,y)=>x-y);for(let j=0;j<a.length;j+=2){let x=max(0,a[j]),y=min(W,a[j+1]);if(y>x)pix.fill(color,t*W+x,t*W+y)}a.length=0}}
function box(c,x,y,w,h){poly(c,[x,y,x+w,y,x+w,y+h,x,y+h])}
function oval(c,x,y,w,h=w){let p=[];for(let i=0;i<56;i++)p.push(x+w*cos(i*PI/28),y+h*sin(i*PI/28));poly(c,p)}
function line(c,w,...p){for(let i=2;i<p.length;i+=2){let x=p[i-2],y=p[i-1],a=p[i],b=p[i+1],k=w/2/Math.hypot(a-x,b-y),u=(b-y)*k,v=(x-a)*k;if(k<Infinity)poly(c,[x+u,y+v,a+u,b+v,a-u,b-v,x-u,y-v]);if(i==2)oval(c,x,y,w/2);oval(c,a,b,w/2)}}
function path(c,...p){if(p.length%4!=2){console.log(p);p.push(...p.slice(-2))}let q=p.slice(0,2);for(let i=2;i<p.length;i+=4){let x=q.at(-2),y=q.at(-1);for(let j=1;j<=18;j++){let t=j/18,u=1-t;q.push(x*u*u+2*u*t*p[i]+t*t*p[i+2],y*u*u+2*u*t*p[i+1]+t*t*p[i+3])}}poly(c,q)}
let ink='292039',white='fffef5',blue='123653',gold='ffbd48',red='ef553d',skin='ffdeca',shade='f6ac95'
const font={
A:'06 20 46/14 34',C:'41 30 10 01 05 16 36 45',E:'40 00 06 46/03 33',F:'40 00 06/03 33',O:'10 30 41 45 36 16 05 01 10',S:'41 30 10 01 02 13 33 44 45 36 16 05',T:'00 40/20 26',I:'00 40/20 26/06 46',N:'06 00 46 40',M:'06 00 23 40 46',R:'06 00 30 41 42 33 03/23 46',G:'41 30 10 01 05 16 36 45 43 23',B:'06 00 30 41 42 33 03/33 44 45 36 06',L:'00 06 46',K:'00 06/40 03 46',
朝:'02 42/20 24/14 44 47 17 14/15 45/09 59/27 2b/4b 69 61 a1 ab 9b/64 a4/67 a7',
寝:'13 11 a1 a3/50 51/04 15/07 16/21 2b/43 93 95 45/54 94/37 36 b6 b7/48 98 7a 4b/58 8a bb',
坊:'03 43/20 29/0a 48/70 72/42 b2/62 68 5a 4b/65 a5 9b 8b',
し:'20 29 4b 7a 98',た:'03 63/40 1a/65 a4/68 69 7a ba',
駅:'51 11 17 57 4b 3b/13 43/15 45/31 37/08 0a/18 19/28 29/38 39/5b 69 61 a1 a5 65/85 99 bb',
前:'20 32/80 72/02 b2/1b 14 54 5b 4b/16 56/18 58/74 79/a4 ab 9b',
シ:'11 42/04 35/1a 59 87 a3',ャ:'06 a4 88/31 6b',キ:'13 92/06 b5/40 6b',ッ:'04 16/33 45/92 77 4a',
プ:'12 82 76 59 2a/91 a0 b1 a2 91',ュ:'24 84 79/09 b9',ひ:'03 31 17 29 4a 79 86 81 b5',と:'20 45/93 46 28 39 5a aa',口:'11 a1 aa 1a 11',ゴ:'13 93 99 19/80 91/a0 b1',ク:'40 34 06/32 92 86 68 3a',ふ:'31 62 43/45 67 69 5a 39/17 09/97 a9',ぅ:'31 72/15 54 84 96 88 6a',
出:'12 16 96 92/50 5a/07 0a aa a7',勤:'02 52/11 13/41 43/04 54 56 06 04/30 3a/18 58/0a 59/64 b4 ab 9b/80 78 6b',
'！':'50 57/5a 5b','。':'18 28 39 2a 1a 09 18','、':'17 3a',へ:'06 43 a8'
}
function txt(t,x,y,s,c=white,w=.95){let a=[...t],width=u=>u.charCodeAt(0)<128?6:14;x-=a.reduce((v,u)=>v+width(u),0)*s/2
for(let u of a){let en=width(u)==6,k=en?s:s*.56;enter(x+s*.6,y,k);if(font[u])for(let seg of font[u].split('/'))line(c,w*(en?1:1.18),...seg.split(' ').flatMap(p=>[parseInt(p[0],16),parseInt(p[1],16)]));out();x+=width(u)*s}}
function star(x,y,r,c=white){enter(x,y,r);path(c,0,-1,0,0,.7,0,0,0,0,1,0,0,-.7,0,0,0,0,-1);out()}
function mix(a,b,t){let n=0;for(let i=0;i<24;i+=8)n+=round(((a>>i)&255)*(1-t)+((b>>i)&255)*t)<<i;return n.toString(16)}
function grad(a,b,h=540){for(let i=0;i<h;i++)pix.fill(parseInt(mix(a,b,i/h),16),i*W*S,(i+1)*W*S)}
function sun(x,y,r,c){oval(c,x,y,r);for(let j=0;j<13;j++){enter(x,y,1,j*PI*2/13);poly(c,[r+3,-3,r*1.34,0,r+3,3]);out()}}
function can(t,open=true){
oval(ink,0,246,80,13);box(ink,-80,0,160,247);box('a2b7be',-78,0,156,246);oval('ddecf2',0,244,78,12)
box(blue,-78,9,156,230);oval(blue,0,238,78,12)
for(let [x,w,c] of [[-78,8,'446684'],[-70,3,'8aadbb'],[-67,15,'28506d'],[46,27,'09223c'],[73,4,'446684']])box(c,x,10,w,229)
box(gold,-78,31,156,4);box(gold,-78,208,156,4)
sun(0,93,37,gold);box(blue,-49,94,98,34);box(red,-78,96,156,8);box(gold,-78,108,156,3)
txt('MORNING',0,127,3.3);txt('COFFEE',0,154,3.8);txt('BLACK',0,188,1.64,gold)
oval(ink,0,0,81,14);oval(white,0,-1,79,12);oval('8b9eaf',0,-1,73,9);oval('cddde2',0,-2,69,7)
if(open)oval(ink,0,-5,23,4)
oval('748797',0,1,14,5);oval(white,0,0,11,4);oval('8b9eaf',0,0,7,2)
if(t>=0&&t<=1)star(-74+t*149,11,18*sin(t*PI))}
function bg(i,t){
let station=i>=5&&i<=11,home=i<4,cafe=i==13
grad(0x65caf2,0xffefb9,300);box('d8c8b7',0,297,960,244)
if(i>=14){grad(0xffb334,0xffefad,297);box('fff4d6',0,297,960,250);oval('ffe5a0',480,297,210,35);return}
if(home){grad(0xffd59c,0xfff4d3);box('e9af83',0,297,960,250)
for(let x=0;x<=960;x+=240){box('c39172',x-12,-4,220,313);box('c8f2ff',x,0,196,290);box(white,x,148,196,9);box(white,x+92,0,10,290);poly(white,[x,290,x+98,187,x+181,187,x+80,290])}
if(i<3){box('b77657',0,313,960,80);box('eedacf',0,393,960,150);oval(white,325,427,265,89);return}
for(let s of [-1,1]){let x=320+s*(12+500*t);box('915142',s==1?x:x-800,-4,800,560);box('ffcb85',x-5,0,10,540)}
return}
for(let j=0;j<12;j++){let x=(j*110+1200-(station?0:170*t))%1320-140,y=100+60*sin(j*24);box('a9c9d9',x,y,108,297-y);box('edf6ee',x,y,79,297-y);for(let a=y+11;a<280;a+=28)box('84b6c8',x+7,a,66,14)}
sun(480,297,46,'fffdd9')
for(let k=0;k<8;k++){let y=297+4*k*k;box('f8e3c7',0,y,960,2)}
for(let x=-1400;x<2000;x+=180)line('f6e8cd',2,480,297,x,540)
if(station||cafe){
let b=cafe?'814536':'195279',d=cafe?'ffc278':'b4e0eb'
box(b,514,0,470,335);box(d,528,12,440,306)
for(let x=539;x<960;x+=90){box('427087',x,152,76,166);poly('7caab7',[x,152,x+76,152,x+76,194,x,285]);box('e9f7ed',x,229,76,4)}
box(b,496,41,480,104);box(cafe?gold:'67d6b7',496,131,480,9)
if(cafe){txt('CAFE',745,63,8);for(let x=496;x<968;x+=52){box(x%104==80?red:white,x,145,52,28);oval(x%104==80?red:white,x+26,172,26,11)}}
else{txt('駅',638,61,9);txt('STATION',799,76,4.6);box('dae7e4',526,60,42,51);box(b,530,66,34,21);oval(b,536,99,4);oval(b,558,99,4);line(white,3,525,119,537,107,557,107,609-40,119)}
}
if(i==4||i==12)for(let k=0;k<6;k++){let x=(k*270+1550-t*490)%1620-130;box('865445',x-10,112,20,242);oval('49977a',x,108,95,85);oval('85bb67',x-22,72,83,67);oval('bee184',x-52,60,44,36)}
box('ebc59e',0,411,960,130);box('fff5d3',0,407,960,6)
}
function eye(side,blink,shock,happy,focus){
enter(side*55,1,side)
let b=shock?-14:focus?9:0
path(ink,-33,-43+b,2,-61,38,-48,1,-55,-33,-38+b)
if(blink>.85){path(ink,-31,9,1,happy?-22:30,44,4,6,happy?-8:44,-31,9);out();return}
enter(0,6,1,0,(1-blink)*(shock?1.23:1))
path(white,-33,-3,-13,-36,35,-17,42,28,-3,27,-27,27,-33,-3)
let s=shock?14:20;oval(ink,0,2,s,22);oval('924640',0,7,s-3,18);oval('ed9751',0,15,s-6,9);oval(ink,0,1,s*.52,16);oval(white,-8,-10,7);oval(white,10,11,3.6)
path(ink,-34,2,-23,-34,32,-24,39,-22,48,-28,46,-20,38,-15,42,-6,35,6,33,-20,8,-17,-18,-19,-34,2)
line(ink,2,30,-18,40,-29);line('ac5d51',1.5,17,26,27,22);out();out()}
function aoi(i,t){
let u=(i-1)*2+t*2,run=i==3||i==4,walk=i==12||i==13,shock=(i==1&&t>.58)||i==2||run,happy=i>=12||i==11&&t>.47,
bob=run?14*sin(u*16):walk?7*sin(u*9):3*sin(u*4),wind=run?60+22*cos(16*u):14*sin(u*3),
snap=(i==2||i==11)?min(1,t*6):0,scale=[0,.88+.08*t,.94+.08*snap,1-.13*t,.92,.92-.06*min(1,t*3),0,0,.92+.06*t,1,.99-.09*t,.91+.11*snap,.9,.88+.09*t][i]
let lift=i==8?(.5-.5*cos(PI*t)):i==9?1:i==10?(.5+.5*cos(PI*t)):0
let blink=(i==1&&t<.52||i==9||i==10||i==11&&t<.14||i==13&&t>.62)?1:max(0,1-Math.abs((u%2)-1.23)*12)
enter(313,229+bob+(i==1?82*(1-t):0),scale,run?-.07:walk?.035*sin(u*4):i==1?.16*(1-t):happy?.06:0)
let hair='24213a',shine='454366',edge='1b162e',cloth='f9fff6',fold='a2d4df'
path(edge,-158,-6,-187,-183,-28,-201,134,-218,160,-60,163,137,215+wind,237,183+wind,225,159+wind,192,169+wind,285,197+wind,331,-55,433,-194+wind,283,-170+wind,242,-172+wind,197,-196+wind,244,-222+wind,251,-158,144,-158,-6)
for(let s of [-1,1]){
enter(0,0,s);path(shine,146,22,160,197,201+s*wind,223,155+s*wind,197,146,22)
oval(ink,127,40,26,37);oval(skin,127,40,23,34);oval(shade,128,43,14,21);out()}
path(ink,-246,424,-240,229,-183,215,-66,184,-54,146,-58,100,54,100,54,165,72,170,86,189,188,215,245,228,248,424)
path(skin,-55,124,-46,183,-102,195,-76,263,0,282,84,248,95,196,46,181,54,124)
path(shade,-56,114,0,141,56,110,50,161,69,179,32,163,-60,193)
for(let s of [-1,1]){enter(0,0,s)
path(ink,-2,276,43,222,65,164,111,195,185,214,233,225,247,409,128,423,-3,420)
path(cloth,0,281,48,221,67,170,104,194,183,217,230,224,244,412,139,415,0,409)
poly(fold,[67,179,136,201,98,271,48,247,0,295,0,278]);poly(ink,[65,163,121,193,96,255,48,236,0,282]);poly(white,[68,168,117,194,94,251,47,232,9,266]);poly(fold,[207,241,186,337,154,395,180,323]);out()}
line(fold,3,0,283,0,400);oval('4c999f',10,311,6)
path(ink,-140,-31,-139,-179,0,-160,145,-166,140,-22,138,86,88,121,25,162,0,163,-27,161,-89,121,-139,86,-140,-31)
path(skin,-137,-31,-136,-176,0,-157,142,-163,137,-22,134,85,86,118,23,160,0,160,-25,157,-87,118,-135,85,-137,-31)
for(let s of [-1,1]){eye(s,blink,shock,happy,i==11);for(let j=0;j<5;j++)line('f69e91',2,s*(72+j*5),48,s*(69+j*5),55)}
poly('da817a',[-3,49,1,42,2,53])
if(shock||i==10){oval('813849',0,94,shock?21:10,shock?24:8);oval('f37570',0,shock?106:97,shock?14:6,shock?9:3)}
else if(happy){path('772e44',-37,83,-5,95,37,82,5,151,-37,83);path('ff8482',-19,103,0,93,19,102,1,126,-19,103);path(white,-32,86,0,94,32,85,3,102,-32,86)}
else path('a34954',-21,94,0,i<=5?85:99,21,93,0,i<=5?91:105,-21,94)
path(shade,-134,5,-85,-42,-63,-94,-46,-33,17,-26,-22,-52,-22,-95,18,-39,102,-29,123,5,134,59,166,-162,0,-159,-130,-160,-134,5)
path(hair,-151,38,-190,-185,-22,-200,134,-218,155,-64,157,61,176+wind,134,138,111,107,-45,24,-62,-34,-137,-35,-83,3,-40,-53,-54,-64,-119,-88,-56,-125,-25,-136,103,-160+wind,157,-146,80,-151,38)
path(shine,-144,-78,-123,-168,-34,-182,-94,-155,-107,-95,-118,-107,-144,-78)
path(shine,-10,-181,92,-191,133,-94,104,-115,93,-106,62,-161,-10,-181)
for(let s of [-1,1]){enter(0,0,s);path('726689',92,-115,117,-129,139,-112,122,-117,94,-107);path(ink,114,-51,134,153,116+s*wind,212,142+s*wind,145,114,-51);out()}
if(i>=8&&i<=10){
enter(127*(1-lift),319-226*lift,.92+.23*lift,-lift*(.27+(i==9?.36*sin(t*PI):0)))
path(ink,53,139,106,114,111,191,125,222,125,390,85,385,47,194)
path(skin,54,141,104,117,108,191,125,222,120,390,88,385,48,194)
can(-1);for(let j=0;j<4;j++){let x=36+j*5,y=122+j*21;line(ink,24,x,y,83,y+6);line(skin,20,x,y,83,y+6)}out()}
out()
}
function draw(i,t){
bg(i,t)
if(i==6||i==7||i>=14){
let a=i==6?1.48+.37*t:i==7?2.85:i==14?1.94-.34*t:1.6
let y=i==7?132:268-122*a
if(i>=14){oval('eaa04f',314,473,184,17);oval('c57842',314,470,133,11)}
enter(314,y,a);can(t,i!=6&&(i!=7||t>.24))
if(i==7&&t<.39){let d=115*max(0,(t-.19)*5);line(ink,30,6+d,-9-d,86+d,-33-d,130+d,-25-d);line(skin,28,6+d,-9-d,86+d,-33-d,130+d,-25-d);line(white,3,13+d,-13-d,29+d,-18-d)}
if(i==7&&t>.19){let p=min(1,(t-.19)*8);oval(blue,0,-10*p,13,6+12*p);oval(white,0,-10*p,11,5+11*p);oval('91aabd',0,-11*p,7,4+7*p)
for(let j=-3;j<=3;j++){let v=(t-.2)*1.6;if(v<1){line(white,1.75,j*(6+21*v),-14-58*v,j*(13+14*v),-25-52*v);oval(white,35*j*v,-10-110*v+99*v*v,3*(1-v))}}}
out()
}else aoi(i,t)
if(i==2)for(let j=-2;j<2;j++){enter(481,152,1,j*.39);poly(red,[12,0,59,-9,59,7]);out()}
if(i==11||i==12||i==13||i==15)for(let [x,y,j] of [[112,159,0],[486,106,1],[493,330,2],[115,381,3]])star(x,y,9+11*sin(t*6+j)**2)
let cap=['','朝。','寝坊した！','！','駅へ。','駅前。','','プシュッ！','ひと口。','ゴクッ。','ふぅ。','シャキッ！','','出勤。','','朝、シャキッ。'][i]
if(i>=14){
txt('MORNING',723,139,8.4,blue);txt('COFFEE',723,204,9.8,blue);box(red,555,287,336,5)
if(i==15)txt(cap,730,337,4.6,blue,1.26)
}else if(cap){
let s=i==11||i==2?5.25:4.6,w=s*14*[...cap].length+46
let x=732,y=403
poly(i==2||i==11?red:blue,[x-w/2+10,y-18,x+w/2+10,y-18,x+w/2,y+48,x-w/2,y+48])
box(gold,x-w/2,y+48,w,4);txt(cap,x+4,y,s,white,1.25)
}
}
function chunk(n,d){let b=Buffer.alloc(d.length+12);b.writeUInt32BE(d.length);b.write(n,4);d.copy(b,8);b.writeUInt32BE(z.crc32(b.subarray(4,-4)),b.length-4);return b}
function png(k=2){
let w=W/k,h=H/k,b=Buffer.alloc((3*w+1)*h),p=0
for(let y=0;y<H;y+=k){p++;for(let x=0;x<W;x+=k){let r=0,g=0,u=0
for(let j=0;j<k;j++)for(let l=0;l<k;l++){let v=pix[(j+y)*W+x+l];r+=v>>16;g+=v>>8&255;u+=v&255}
b[p++]=r/(k*k);b[p++]=g/(k*k);b[p++]=u/(k*k)}}
let a=Buffer.alloc(13);a.writeUInt32BE(w);a.writeUInt32BE(h,4);a[8]=8;a[9]=2
return Buffer.concat([Buffer.from('89504e470d0a1a0a','hex'),chunk('IHDR',a),chunk('IDAT',z.deflateSync(b,{level:3})),chunk('IEND',Buffer.alloc(0))])}
if(process.argv[2]=='test')for(let i=1;i<=15;i++){draw(i,.52);fs.writeFileSync('/tmp/v'+i+'.png',png(8))}
else{let i=+process.argv[2];for(let j=0;j<48;j++){draw(i,j/47);fs.writeFileSync('/tmp/frame'+((i-1)*48+j),png())}}
