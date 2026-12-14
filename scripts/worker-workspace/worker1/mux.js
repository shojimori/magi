const fs=require('fs'),B=Buffer,{PI,sin,exp,max,min}=Math,R=48000,n=30*R
let sound=new Float32Array(n),seed=123
function noise(){seed=(Math.imul(1664525,seed)+1013904223)>>>0;return seed/2147483648-1}
function add(t,d,v,fn){for(let j=0;j<d*R&&j+t*R<n;j++){let x=j/R;sound[Math.round(t*R)+j]+=v*min(1,x*400,(d-x)*80)*fn(x)}}
function note(t,m,v,d=.45){let a=2*PI*440*2**((m-69)/12);add(t,d,v,x=>(sin(a*x+.46*sin(2*a*x)*exp(-8*x))+.23*sin(2*a*x)+.12*sin(3*a*x))*exp(-3*x/d))}
function drum(t,v){add(t,.21,v,x=>sin(2*PI*(60*x+2.3*(1-exp(-60*x))))*exp(-19*x))}
function hiss(t,v,d){let last=0;add(t,d,v,x=>{let a=noise(),s=a-last;last=a;return s*exp(-4*x/d)})}
for(let bar=0;bar<15;bar++){
let time=bar*2,[root,...ch]=[[50,66,69,73],[47,62,66,69],[43,59,62,66],[45,61,64,71]][bar%4]
if(bar>=13){root=50;ch=[66,69,74]}
let level=bar==8?.15:bar==6||bar==9?.46:1
for(let j=0;j<8;j++){
let t=time+j*.25
if(bar==14&&j>0)break
if(j%4==0)drum(t,.16*level)
if(j%4==2)hiss(t,.075*level,.16)
if(j%2)hiss(t,.038*level,.08)
if([0,3,4,6].includes(j))note(t,root-12+(j==3?7:0),.15*level,.36)
if([0,3,6].includes(j))for(let m of ch)note(t,m,.058*level,bar==14?1.9:.36)
if(bar!=8&&bar!=9&&[0,2,3,5,6].includes(j))note(t,ch[[1,0,2,1,0,1,2,1][j]]+12,.063*level,bar==14?1.9:.38)
}}
for(let t of [.06,.24,.42,.85,1.03,1.21])note(t,96,.13,.16)
for(let j=0;j<14;j++){drum(4.25+j*.29,.13);hiss(4.26+j*.29,.062,.075)}
hiss(4,.09,.65);hiss(12.4,.27,.08);note(12.415,98,.17,.15);hiss(12.48,.22,.9)
for(let t of [16.35,17.22])add(t,.27,.2,x=>sin(2*PI*(360*x-650*x*x))*sin(PI*x/.27)**2)
for(let i=0;i<4;i++){note(20.19+i*.075,78+i*5,.12,.72);note(24+i*.16,74+i*3,.07,.88)}
note(28,86,.12,1.98)
let pcm=B.alloc(2*n)
for(let i=0;i<n;i++)pcm.writeInt16LE(Math.round(31900*Math.tanh(sound[i]*1.45)*min(1,(n-i)/16000)),i*2)
let cat=(...a)=>B.concat(a.map(x=>typeof x=='string'?B.from(x):x)),zero=k=>B.alloc(k),u=(...a)=>{let b=zero(4*a.length);a.forEach((x,i)=>b.writeUInt32BE(x,4*i));return b},h=(...a)=>{let b=zero(2*a.length);a.forEach((x,i)=>b.writeUInt16BE(x,2*i));return b},box=(k,...a)=>{let b=cat(...a);return cat(u(b.length+8),k,b)},full=(k,...a)=>box(k,u(0),...a)
let frames=Array.from({length:720},(_,i)=>fs.readFileSync('/tmp/frame'+i)),sizes=frames.map(f=>f.length),ft=box('ftyp','qt  ',u(0),'qt  '),mat=u(65536,0,0,0,65536,0,0,0,1073741824)
function track(v,start){
let id=v?1:2,w=v?1920:0,y=v?1080:0
let tk=box('tkhd',u(7,0,0,id,0,30000,0,0),h(0,0,v?0:256,0),mat,u(w*65536,y*65536))
let md=full('mdhd',u(0,0,R,n),h(0,0)),hd=full('hdlr','mhlr',v?'vide':'soun',zero(13))
let desc=v?box('png ',zero(6),h(1),zero(16),h(w,y),u(72<<16,72<<16,0),h(1),B.from([3]),'PNG',zero(28),h(24,65535)):box('sowt',zero(6),h(1),zero(8),h(1,16,0,0),u(R*65536))
let offsets=v?sizes.map(s=>{let o=start;start+=s;return o}):[start]
let tbl=box('stbl',full('stsd',u(1),desc),full('stts',u(1,v?720:n,v?2000:1)),full('stsc',u(1,1,v?1:n,1)),full('stsz',v?u(0,720,...sizes):u(2,n)),full('stco',u(offsets.length,...offsets)))
let inf=box('minf',v?box('vmhd',u(1),zero(8)):full('smhd',u(0)),full('hdlr','dhlr','alis',zero(13)),box('dinf',full('dref',u(1),box('alis',u(1)))),tbl)
return box('trak',tk,box('mdia',md,hd,inf))}
let mv=full('mvhd',u(0,0,1000,30000,65536),h(256),zero(10),mat,zero(24),u(3))
let start=ft.length+box('moov',mv,track(true,0),track(false,0)).length+8
let moov=box('moov',mv,track(true,start+pcm.length),track(false,start))
let movie=cat(ft,moov,box('mdat',pcm,...frames))
fs.writeFileSync('output/aoi-coffee.mov',movie)
