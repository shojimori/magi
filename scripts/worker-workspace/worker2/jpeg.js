const B=Buffer,zig=[0,1,8,16,9,2,3,10,17,24,32,25,18,11,4,5,12,19,26,33,40,48,41,34,27,20,13,6,7,14,21,28,35,42,49,56,57,50,43,36,29,22,15,23,30,37,44,51,58,59,52,45,38,31,39,46,53,60,61,54,47,55,62,63]
let Q=zig.map(i=>Math.round(3+0.54*((i>>3)+(i%8))**1.65)),dc=Array.from({length:12},(_,i)=>i),ac=[0,1,2,3,4,5,6,17,18,33,49,65,81,97,113,129,145,161,177,193,209,225,240]
for(let r=0;r<16;r++)for(let k=1;k<=10;k++)if(!ac.includes(r*16+k))ac.push(r*16+k)
function table(id,arr,lens,T){
let code=0,i=0
for(let n=1;n<=16;n++){for(let j=0;j<lens[n-1];j++)T[arr[i++]]=[code++,n];code*=2}
return [id,...lens,...arr]}
let D=[],A=[],ht=[...table(0,dc,[0,0,0,12,...Array(12).fill(0)],D),...table(16,ac,[0,0,4,2,4,5,8,0,0,0,139,...Array(5).fill(0)],A)]
function marker(k,a){return [255,k,(a.length+2)>>8,(a.length+2)&255,...a]}
const head=B.from([255,216,...marker(224,[74,70,73,70,0,1,1,0,0,1,0,1,0,0]),...marker(219,[0,...Q]),...marker(192,[8,4,56,7,128,3,1,34,0,2,17,0,3,17,0]),...marker(196,ht),...marker(218,[3,1,0,2,0,3,0,0,63,0])])
let out=B.alloc(6000000),idx,buf,nbit
function put(val,n){buf=(buf<<n)|val;nbit+=n;while(nbit>=8){nbit-=8;let v=(buf>>>nbit)&255;out[idx++]=v;if(v==255)out[idx++]=0}}
function val(v,r,T){let n=32-Math.clz32(Math.abs(v)),h=T[r*16+n];put(h[0],h[1]);if(n)put(v<0?v+(1<<n)-1:v,n)}
let M=new Float64Array(64),tmp=M.slice(),coef=M.slice(),prev=[0,0,0]
for(let i=0;i<64;i++)M[i]=Math.cos((i%8+.5)*(i>>3)*Math.PI/8)*((i>>3)?0.5:Math.SQRT1_2/2)
function pass(src,dst){for(let y=0;y<64;y+=8){let a=src[y],b=src[y+1],c=src[y+2],d=src[y+3],e=src[y+4],f=src[y+5],g=src[y+6],h=src[y+7]
for(let k=0;k<64;k+=16){dst[k+(y>>3)]=M[k]*(a+h)+M[k+1]*(b+g)+M[k+2]*(c+f)+M[k+3]*(d+e)
dst[k+8+(y>>3)]=M[k+8]*(a-h)+M[k+9]*(b-g)+M[k+10]*(c-f)+M[k+11]*(d-e)}}}
function block(s,ch){pass(s,tmp);pass(tmp,coef);let v=Math.round(coef[0]/Q[0]);val(v-prev[ch],0,D);prev[ch]=v;let r=0
for(let i=1;i<64;i++){v=Math.round(coef[zig[i]]/Q[i]);if(!v){r++;continue}while(r>=16){put(A[240][0],A[240][1]);r-=16}val(v,r,A);r=0}if(r)put(0,3)}
let Y=M.slice(),U=M.slice(),V=M.slice()
module.exports=rgb=>{head.copy(out);idx=head.length;buf=nbit=0;prev.fill(0)
for(let y=0;y<1080;y+=16)for(let x=0;x<1920;x+=16){U.fill(0);V.fill(0)
for(let t=0;t<4;t++){for(let j=0;j<8;j++){let i=(Math.min(1079,y+(t&2)*4+j)*1920+x+(t&1)*8)*3
for(let k=0;k<8;k++,i+=3){let r=rgb[i],g=rgb[i+1],b=rgb[i+2],l=.299*r+.587*g+.114*b,p=(j>>1)*8+(k>>1)+(t&1)*4+(t&2)*16
Y[j*8+k]=l-128;U[p]+=.141*(b-l);V[p]+=.1783*(r-l)}}block(Y,0)}
block(U,1);block(V,2)}
put(127,7);out[idx++]=255;out[idx++]=217;return B.from(out.subarray(0,idx))}
